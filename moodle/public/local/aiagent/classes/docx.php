<?php
// This file is part of Moodle - http://moodle.org/

namespace local_aiagent;

defined('MOODLE_INTERNAL') || die();

/**
 * Сборка документа Word по шаблону вуза (templates/osu.docx): титульный лист, рамки,
 * поля и стили берутся из шаблона, текст модели вставляется вместо маркера {{BODY}}.
 *
 * Правила нормоконтроля применяются кодом, а не просьбой к модели:
 * - только короткое тире;
 * - перед перечислением двоеточие;
 * - пункт перечисления с тире и строчной буквы, в конце точка с запятой, у последнего точка;
 * - разделы нумеруются «1 Название», таблицы «Таблица N – Название»;
 * - рисунок по центру, под ним «Рисунок N – Название».
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class docx {

    /** @var string[] абзацы WordprocessingML */
    private array $body = [];
    private int $tables = 0;
    /** @var string[] PNG рисунков по порядку, в документе word/media/figN.png */
    private array $images = [];

    /**
     * @param array $title поля титульного листа: DOCTYPE, SUBTITLE, DISCIPLINE, TITLE, ...
     */
    public function __construct(private array $title) {
    }

    public function heading(int $num, string $text): void {
        $this->body[] = '<w:p><w:pPr><w:pStyle w:val="Heading1"/><w:numPr><w:ilvl w:val="0"/><w:numId w:val="0"/></w:numPr>'
            . '<w:ind w:firstLine="0" w:start="0" w:end="0"/><w:jc w:val="left"/></w:pPr>'
            . $this->run(($num ? "$num " : '') . self::clean_heading($text)) . '</w:p>';
    }

    /** Подраздел «2.1 Название»: полужирный, без отступа, держится со следующим абзацем. */
    public function subheading(string $text): void {
        $this->body[] = '<w:p><w:pPr><w:pStyle w:val="Normal"/><w:keepNext w:val="true"/><w:spacing w:before="180" w:after="0"/>'
            . '<w:ind w:firstLine="708" w:end="0"/><w:jc w:val="left"/></w:pPr>' . $this->run(rtrim(self::typo($text), ' .'), 28, true) . '</w:p>';
    }

    public function paragraph(string $text): void {
        $this->body[] = $this->para(self::typo($text), 'both', 708);
    }

    /**
     * Перечисление по правилам нормоконтроля. Предыдущий абзац должен кончаться двоеточием.
     *
     * @param string[] $items
     */
    public function items(array $items): void {
        $items = array_values(array_filter(array_map('trim', $items), 'strlen'));
        if (!$items) {
            return;
        }
        $this->colon_before();
        $n = count($items);
        foreach ($items as $i => $item) {
            $item = self::typo(preg_replace('/^[-–—•*\d.)\s]+/u', '', $item));
            $item = rtrim($item, " .;,:");
            // Строчная буква, кроме аббревиатур (ГОСТ, HTML).
            if (!preg_match('/^\p{Lu}{2}/u', $item)) {
                $item = \core_text::strtolower(\core_text::substr($item, 0, 1)) . \core_text::substr($item, 1);
            }
            $this->body[] = $this->para('– ' . $item . ($i === $n - 1 ? '.' : ';'), 'both', 708);
        }
    }

    /**
     * Нумерованное перечисление: шаги «1) ...;», вопросы «1 Текст?» с сохранением знака вопроса.
     *
     * @param string[] $items
     */
    public function numbered(array $items, bool $questions = false): void {
        $items = array_values(array_filter(array_map('trim', $items), 'strlen'));
        if (!$items) {
            return;
        }
        if (!$questions) {
            $this->colon_before();
        }
        $n = count($items);
        foreach ($items as $i => $item) {
            $item = self::typo(preg_replace('/^\s*\d+[.)]\s*/u', '', $item));
            if ($questions) {
                $item = rtrim($item, ' .;') . (preg_match('/\?$/u', $item) ? '' : '?');
                $this->body[] = $this->para(($i + 1) . ' ' . $item, 'both', 708);
                continue;
            }
            $item = rtrim($item, ' .;,:');
            if (!preg_match('/^\p{Lu}{2}/u', $item)) {
                $item = \core_text::strtolower(\core_text::substr($item, 0, 1)) . \core_text::substr($item, 1);
            }
            $this->body[] = $this->para(($i + 1) . ') ' . $item . ($i === $n - 1 ? '.' : ';'), 'both', 708);
        }
    }

    public function code(string $text): void {
        foreach (preg_split('/\R/u', rtrim($text)) as $line) {
            $this->body[] = '<w:p><w:pPr><w:pStyle w:val="Normal"/><w:spacing w:before="0" w:after="0" w:line="240" w:lineRule="auto"/>'
                . '<w:ind w:firstLine="0" w:start="0" w:end="0"/><w:jc w:val="left"/></w:pPr>'
                . '<w:r><w:rPr><w:rFonts w:ascii="Courier New" w:hAnsi="Courier New" w:cs="Courier New"/><w:sz w:val="24"/>'
                . '<w:szCs w:val="24"/></w:rPr><w:t xml:space="preserve">' . self::x($line) . '</w:t></w:r></w:p>';
        }
    }

    /**
     * Таблица с названием над ней, первая строка - шапка.
     *
     * @param string[][] $rows
     */
    public function table(string $caption, array $rows): void {
        $rows = array_values(array_filter($rows, fn($r) => is_array($r) && $r));
        if (!$rows) {
            return;
        }
        $this->tables++;
        $cols = max(array_map('count', $rows));
        // Ширина колонок по длине текста: узкая «Вариант» или «Оценка» не съедает половину таблицы.
        $len = array_fill(0, $cols, 1);
        foreach ($rows as $row) {
            for ($c = 0; $c < $cols; $c++) {
                $len[$c] = max($len[$c], min(60, \core_text::strlen((string)($row[$c] ?? ''))));
            }
        }
        $widths = array_map(fn($l) => max(1450, (int)(9355 * $l / array_sum($len))), $len);
        $widths[$cols - 1] += 9355 - array_sum($widths);
        $this->body[] = '<w:p><w:pPr><w:pStyle w:val="Normal"/><w:keepNext w:val="true"/><w:ind w:firstLine="0" w:start="0" w:end="0"/>'
            . '<w:jc w:val="left"/></w:pPr>' . $this->run("Таблица {$this->tables} – "
                . self::clean_heading(preg_replace('/^\s*таблица\s*\d*\s*[.–:-]?\s*/iu', '', $caption))) . '</w:p>';
        $b = '<w:%s w:val="single" w:sz="4" w:space="0" w:color="000000"/>';
        $borders = implode('', array_map(fn($s) => sprintf($b, $s), ['top', 'left', 'bottom', 'right', 'insideH', 'insideV']));
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="9355" w:type="dxa"/><w:tblBorders>' . $borders . '</w:tblBorders>'
            . '<w:tblLayout w:type="fixed"/></w:tblPr><w:tblGrid>'
            . implode('', array_map(fn($w) => '<w:gridCol w:w="' . $w . '"/>', $widths)) . '</w:tblGrid>';
        foreach ($rows as $ri => $row) {
            $xml .= '<w:tr>' . ($ri === 0 ? '<w:trPr><w:tblHeader/></w:trPr>' : '');
            for ($c = 0; $c < $cols; $c++) {
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="' . $widths[$c] . '" w:type="dxa"/></w:tcPr><w:p><w:pPr><w:pStyle w:val="Normal"/>'
                    . '<w:spacing w:before="20" w:after="20" w:line="240" w:lineRule="auto"/><w:ind w:firstLine="0" w:start="57" w:end="57"/>'
                    . '<w:jc w:val="' . ($ri === 0 ? 'center' : 'left') . '"/></w:pPr>'
                    . $this->run(self::typo((string)($row[$c] ?? '')), 24, $ri === 0) . '</w:p></w:tc>';
            }
            $xml .= '</w:tr>';
        }
        $this->body[] = $xml . '</w:tbl>';
        // После таблицы пустая строка, чтобы следующий абзац не прилипал.
        $this->body[] = '<w:p><w:pPr><w:pStyle w:val="Normal"/></w:pPr></w:p>';
    }

    /**
     * Рисунок по ширине текста (не шире 16 см) с подписью под ним. Возвращает номер рисунка.
     */
    public function figure(string $png, string $caption): int {
        $this->images[] = $png;
        $n = count($this->images);
        [$w, $h] = getimagesizefromstring($png) ?: [800, 600];
        // Рисунки отрисованы с 110 dpi; крупные ужимаются в поле текста, высота не больше 20 см.
        $cx = (int)($w * 914400 / 110);
        $cy = (int)($h * 914400 / 110);
        $k = min(1, 5760000 / max(1, $cx), 7200000 / max(1, $cy));
        $cx = (int)($cx * $k);
        $cy = (int)($cy * $k);
        $id = 1000 + $n;
        $this->body[] = '<w:p><w:pPr><w:pStyle w:val="Normal"/><w:keepNext w:val="true"/><w:spacing w:before="120" w:after="0"/>'
            . '<w:ind w:firstLine="0" w:start="0" w:end="0"/><w:jc w:val="center"/></w:pPr><w:r><w:drawing>'
            . '<wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
            . '<wp:docPr id="' . $id . '" name="Рисунок ' . $n . '"/>'
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>'
            . '<pic:nvPicPr><pic:cNvPr id="' . $id . '" name="fig' . $n . '.png"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="rIdFig' . $n . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic>'
            . '</wp:inline></w:drawing></w:r></w:p>';
        $caption = self::clean_heading(preg_replace('/^\s*рисунок\s*\d*\s*[.–:-]?\s*/iu', '', $caption));
        $this->body[] = '<w:p><w:pPr><w:pStyle w:val="Normal"/><w:spacing w:before="60" w:after="200"/>'
            . '<w:ind w:firstLine="0" w:start="0" w:end="0"/><w:jc w:val="center"/></w:pPr>'
            . $this->run("Рисунок $n – $caption") . '</w:p>';
        return $n;
    }

    /**
     * Собрать файл и вернуть его содержимое.
     */
    public function build(): string {
        global $CFG;
        $tmp = make_request_directory() . '/doc.docx';
        copy($CFG->dirroot . '/local/aiagent/templates/osu.docx', $tmp);
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            throw new \moodle_exception('error', 'moodle', '', null, 'не открывается шаблон docx');
        }
        $xml = $zip->getFromName('word/document.xml');
        foreach ($this->title as $k => $v) {
            $xml = str_replace('{{' . $k . '}}', self::x(self::typo((string)$v)), $xml);
        }
        // Незаполненные поля титульника остаются пустыми строками.
        $xml = preg_replace('/\{\{(?!BODY)[A-Z0-9_]+\}\}/', '', $xml);
        $xml = str_replace('<w:p><w:r><w:t>{{BODY}}</w:t></w:r></w:p>', implode('', $this->body), $xml);
        $zip->addFromString('word/document.xml', $xml);
        if ($this->images) {
            $rels = $zip->getFromName('word/_rels/document.xml.rels');
            $add = '';
            foreach ($this->images as $i => $png) {
                $n = $i + 1;
                $zip->addFromString("word/media/fig$n.png", $png);
                $add .= '<Relationship Id="rIdFig' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
                    . 'relationships/image" Target="media/fig' . $n . '.png"/>';
            }
            $zip->addFromString('word/_rels/document.xml.rels', str_replace('</Relationships>', $add . '</Relationships>', $rels));
        }
        $zip->close();
        return file_get_contents($tmp);
    }

    private function colon_before(): void {
        $last = count($this->body) - 1;
        if ($last < 0 || strpos($this->body[$last], '<w:tbl>') === 0) {
            return;
        }
        $this->body[$last] = preg_replace_callback('#([^<>]*?)[\s.;,]*(</w:t></w:r></w:p>)$#u',
            fn($m) => rtrim($m[1], ':') . ':' . $m[2], $this->body[$last]);
    }

    private function para(string $text, string $jc, int $firstline): string {
        return '<w:p><w:pPr><w:pStyle w:val="Normal"/><w:ind w:firstLine="' . $firstline . '" w:end="0"/><w:jc w:val="' . $jc . '"/></w:pPr>'
            . $this->run($text) . '</w:p>';
    }

    private function run(string $text, int $size = 28, bool $bold = false): string {
        return '<w:r><w:rPr>' . ($bold ? '<w:b/><w:bCs/>' : '') . '<w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/></w:rPr>'
            . '<w:t xml:space="preserve">' . self::x($text) . '</w:t></w:r>';
    }

    /** Типографика нормоконтроля: короткое тире, без markdown-разметки модели. */
    public static function typo(string $s): string {
        $s = str_replace(['—', '&mdash;'], '–', $s);
        $s = preg_replace('/\s+-\s+/u', ' – ', $s);
        $s = preg_replace('/\*\*([^*]+)\*\*|__([^_]+)__/u', '$1$2', $s);
        $s = preg_replace('/`([^`]+)`/u', '$1', $s);
        return trim(preg_replace('/[ \t]+/u', ' ', $s));
    }

    /** Заголовок по ГОСТ: без своей нумерации и без точки в конце. */
    private static function clean_heading(string $s): string {
        $s = preg_replace('/^\s*(\d+[.)]?\s*)+/u', '', self::typo($s));
        return rtrim($s, ' .');
    }

    private static function x(string $s): string {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
