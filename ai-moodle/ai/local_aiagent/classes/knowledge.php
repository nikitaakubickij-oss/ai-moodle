<?php
// This file is part of Moodle - http://moodle.org/

namespace local_aiagent;

defined('MOODLE_INTERNAL') || die();

/**
 * База знаний: источники (учебники, РПД, ФГОС) по направлениям и поиск по фрагментам.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class knowledge {


    const CHUNK_CHARS = 1200;

    /**
     * Добавить источник и проиндексировать его.
     *
     * @return array [sourceid, число фрагментов, есть ли векторы]
     */
    public static function add_source(int $categoryid, string $title, string $citation, string $text, bool $private = false): array {
        global $DB, $USER;
        $text = trim(preg_replace("/[ \t]+/u", ' ', str_replace("\r", '', $text)));
        if ($text === '') {
            throw new \moodle_exception('error', 'moodle', '', null, 'пустой текст источника');
        }
        $sourceid = $DB->insert_record('local_aiagent_source', (object)[
            'categoryid' => $categoryid,
            'title' => \core_text::substr($title, 0, 1333),
            'citation' => $citation,
            'userid' => $USER->id,
            'private' => $private ? 1 : 0,
            'timecreated' => time(),
        ]);
        $chunks = self::chunk($text);
        $vectors = [];
        foreach (array_chunk($chunks, 16) as $batch) {
            $v = llm::embed($batch);
            if ($v === null) {
                $vectors = null;
                break;
            }
            $vectors = array_merge($vectors, $v);
        }
        foreach ($chunks as $i => $c) {
            $DB->insert_record('local_aiagent_chunk', (object)[
                'sourceid' => $sourceid,
                'categoryid' => $categoryid,
                'chunkno' => $i,
                'content' => $c,
                'embedding' => $vectors ? json_encode(array_map(fn($x) => round($x, 5), $vectors[$i])) : null,
            ]);
        }
        return [$sourceid, count($chunks), (bool)$vectors];
    }

    public static function delete_source(int $sourceid): void {
        global $DB;
        $DB->delete_records('local_aiagent_chunk', ['sourceid' => $sourceid]);
        $DB->delete_records('local_aiagent_source', ['id' => $sourceid]);
    }

    /**
     * Абзацы склеиваются во фрагменты около CHUNK_CHARS, соседние фрагменты перекрываются абзацем.
     */
    public static function chunk(string $text): array {
        $paras = preg_split("/\n\s*\n|\n(?=\s*[А-ЯA-Z0-9])/u", $text, -1, PREG_SPLIT_NO_EMPTY);
        $chunks = [];
        $cur = '';
        $last = '';
        foreach ($paras as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            // Слишком длинный абзац режется по предложениям.
            $pieces = \core_text::strlen($p) > self::CHUNK_CHARS
                ? preg_split('/(?<=[.!?])\s+/u', $p) : [$p];
            foreach ($pieces as $piece) {
                if ($cur !== '' && \core_text::strlen($cur) + \core_text::strlen($piece) > self::CHUNK_CHARS) {
                    $chunks[] = $cur;
                    $cur = \core_text::strlen($last) < self::CHUNK_CHARS / 3 ? $last : '';
                }
                $cur = trim($cur . "\n" . $piece);
                $last = $piece;
            }
        }
        if ($cur !== '') {
            $chunks[] = $cur;
        }
        return $chunks;
    }

    /**
     * Категория курса и все её родители, плюс 0 (общие источники).
     */
    public static function scope_for_course(?int $courseid): array {
        global $DB;
        $ids = [0];
        if ($courseid && $courseid != SITEID && ($catid = $DB->get_field('course', 'category', ['id' => $courseid]))) {
            $path = $DB->get_field('course_categories', 'path', ['id' => $catid]);
            $ids = array_merge($ids, array_map('intval', array_filter(explode('/', (string)$path))));
        }
        return $ids;
    }

    /**
     * Поиск фрагментов: по векторам bge-m3, если они есть, иначе по совпадению основ слов.
     *
     * @return array список ['id','sourceid','title','content','score']
     */
    public static function search(string $query, array $categoryids, int $k = 6, ?array $sourceids = null, ?float $min = null): array {
        global $DB;
        [$insql, $params] = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED);
        // Общие источники видят все, личные файлы - только их владелец.
        global $USER;
        $where = "c.categoryid $insql AND (s.private = 0 OR s.userid = :me)";
        $params['me'] = $USER->id;
        if ($sourceids !== null) {
            if (!$sourceids) {
                return [];
            }
            [$srcsql, $srcparams] = $DB->get_in_or_equal($sourceids, SQL_PARAMS_NAMED, 'src');
            $where .= " AND c.sourceid $srcsql";
            $params += $srcparams;
        }
        $rows = $DB->get_records_sql("SELECT c.id, c.sourceid, c.content, c.embedding, s.title
                                        FROM {local_aiagent_chunk} c
                                        JOIN {local_aiagent_source} s ON s.id = c.sourceid
                                       WHERE $where", $params);
        if (!$rows) {
            return [];
        }
        $qv = null;
        if (array_filter($rows, fn($r) => !empty($r->embedding))) {
            $qv = llm::embed([$query])[0] ?? null;
        }
        $qstems = self::stems($query);
        $scored = [];
        foreach ($rows as $r) {
            if ($qv && $r->embedding) {
                $score = self::cosine($qv, json_decode($r->embedding, true));
            } else {
                $cstems = self::stems($r->content);
                $score = $qstems ? count(array_intersect_key($qstems, $cstems)) / count($qstems) : 0;
            }
            $scored[] = ['id' => (int)$r->id, 'sourceid' => (int)$r->sourceid, 'title' => $r->title,
                'content' => $r->content, 'score' => round($score, 3)];
        }
        usort($scored, fn($a, $b) => $b['score'] <=> $a['score']);
        // У bge-m3 несвязанные тексты дают косинус 0.2-0.3, связанные от 0.45.
        $min = $min ?? ($qv ? 0.4 : 0.05);
        return array_values(array_filter(array_slice($scored, 0, $k), fn($x) => $x['score'] >= $min));
    }

    public static function sources(array $ids): array {
        global $DB;
        return $ids ? $DB->get_records_list('local_aiagent_source', 'id', array_unique($ids)) : [];
    }

    /** Расширения файлов, из которых умеем достать текст. */
    const FILE_TYPES = ['.txt', '.md', '.docx', '.pdf'];

    /**
     * Текст из загруженного файла: txt, md, docx, pdf.
     */
    public static function extract_text(\stored_file $file): string {
        $tmp = $file->copy_content_to_temp();
        try {
            return self::text_from_path($tmp, $file->get_filename());
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Текст из файла на диске; тип определяется по имени файла.
     */
    public static function text_from_path(string $path, string $filename): string {
        global $CFG;
        $name = \core_text::strtolower($filename);
        if (preg_match('/\.docx$/', $name)) {
            $zip = new \ZipArchive();
            $xml = '';
            if ($zip->open($path) === true) {
                $xml = (string)$zip->getFromName('word/document.xml');
                $zip->close();
            }
            $xml = preg_replace('#</w:p>#', "\n\n", $xml);
            $xml = preg_replace('#<w:tab/>#', "\t", $xml);
            return trim(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8'));
        }
        if (preg_match('/\.pdf$/', $name)) {
            // Ghostscript есть в образе Moodle (им пользуется аннотирование PDF), pdftotext нет.
            $gs = !empty($CFG->pathtogs) && is_executable($CFG->pathtogs) ? $CFG->pathtogs : '/usr/bin/gs';
            $out = [];
            exec('timeout 120 ' . escapeshellarg($gs) . ' -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=txtwrite -sOutputFile=- '
                . escapeshellarg($path) . ' 2>/dev/null', $out);
            // txtwrite выравнивает текст пробелами под позиции на странице.
            $text = preg_replace('/[ \t]{2,}/u', ' ', implode("\n", $out));
            return trim(preg_replace("/\n{3,}/u", "\n\n", $text));
        }
        return (string)file_get_contents($path);
    }

    private static function stems(string $text): array {
        $out = [];
        foreach (preg_split('/[^\p{L}\p{N}]+/u', \core_text::strtolower($text), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            if (\core_text::strlen($w) > 3) {
                $out[\core_text::substr($w, 0, 5)] = true;
            }
        }
        return $out;
    }

    private static function cosine(array $a, array $b): float {
        $dot = $na = $nb = 0.0;
        $n = min(count($a), count($b));
        for ($i = 0; $i < $n; $i++) {
            $dot += $a[$i] * $b[$i];
            $na += $a[$i] * $a[$i];
            $nb += $b[$i] * $b[$i];
        }
        return ($na && $nb) ? $dot / sqrt($na * $nb) : 0.0;
    }
}
