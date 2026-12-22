<?php
// This file is part of Moodle - http://moodle.org/

namespace local_aiagent;

defined('MOODLE_INTERNAL') || die();

/**
 * Рисунки для документов: модель описывает рисунок данными, а рисуют его программы в контейнере.
 *
 * - Схема (блок-схема алгоритма, структура данных): текст Graphviz DOT от модели, рисует dot.
 *   Атрибуты, которые читают файлы с диска (image, shapefile, HTML-метки с <IMG>), отклоняются.
 * - График: модель даёт только числа и подписи, скрипт gnuplot собирается здесь. Код модели
 *   не выполняется ни в каком виде.
 *
 * Пакеты ставит provision-webserver.sh рядом с moodle-docker.
 *
 * @package    local_aiagent
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class figure {

    const FONT = 'DejaVu Sans';

    /**
     * Схема из DOT. Null, если описание небезопасно или dot его не отрисовал.
     */
    public static function scheme(string $dot): ?string {
        $dot = trim($dot);
        if (!preg_match('/^\s*(strict\s+)?(di)?graph\b[^{]*\{/i', $dot)
                || preg_match('/\b(image|shapefile|imagepath|fontpath|fontnames|stylesheet)\b|=\s*</i', $dot)
                || strlen($dot) > 8000) {
            return null;
        }
        // Кириллица и единый вид: шрифты задаются до описаний модели, её атрибуты их переопределят.
        $defaults = sprintf('graph [fontname="%1$s" dpi=110 pad=0.2]; node [fontname="%1$s" fontsize=11]; '
            . 'edge [fontname="%1$s" fontsize=10]; ', self::FONT);
        $dot = preg_replace('/\{/', '{ ' . $defaults, $dot, 1);
        return self::exec(['dot', '-Tpng'], $dot);
    }

    /**
     * График по данным: type line|bar|scatter, xlabel, ylabel, series [{name, x[], y[]}].
     */
    public static function plot(array $p): ?string {
        $series = [];
        foreach (array_slice($p['series'] ?? [], 0, 5) as $s) {
            $x = array_values($s['x'] ?? []);
            $y = array_values($s['y'] ?? []);
            $n = min(count($x), count($y), 60);
            if ($n < 2) {
                continue;
            }
            $rows = [];
            for ($i = 0; $i < $n; $i++) {
                if (!is_numeric($y[$i])) {
                    continue 2;
                }
                // Для столбчатой диаграммы x может быть подписью категории.
                $rows[] = (is_numeric($x[$i]) ? (float)$x[$i] : '"' . self::label((string)$x[$i]) . '"') . ' ' . (float)$y[$i];
            }
            $series[] = ['name' => self::label((string)($s['name'] ?? '')), 'rows' => $rows,
                'cats' => !is_numeric($x[0])];
        }
        if (!$series) {
            return null;
        }
        $type = in_array($p['type'] ?? '', ['line', 'bar', 'scatter']) ? $p['type'] : 'line';
        $script = "set terminal pngcairo size 880,520 font '" . self::FONT . ",11'\n"
            . "set encoding utf8\nset grid lc rgb '#d0d0d0'\nset border lc rgb '#333333'\n"
            . "set key outside bottom center horizontal\n"
            . "set xlabel \"" . self::label((string)($p['xlabel'] ?? '')) . "\"\n"
            . "set ylabel \"" . self::label((string)($p['ylabel'] ?? '')) . "\"\n";
        if ($type === 'bar') {
            $script .= "set style data histograms\nset style fill solid 0.8 border -1\nset boxwidth 0.8\nset yrange [0:*]\n";
        }
        $plots = [];
        foreach ($series as $k => $s) {
            $script .= "\$d$k << EOD\n" . implode("\n", $s['rows']) . "\nEOD\n";
            $title = $s['name'] !== '' ? "title \"{$s['name']}\"" : 'notitle';
            if ($type === 'bar') {
                $plots[] = "\$d$k using 2:xtic(1) $title";
            } else {
                $using = $s['cats'] ? 'using 0:2:xtic(1)' : 'using 1:2';
                $style = $type === 'scatter' ? 'with points pt 7 ps 1.2' : 'with linespoints lw 2 pt 7 ps 0.8';
                $plots[] = "\$d$k $using $style $title";
            }
        }
        $script .= 'plot ' . implode(', ', $plots) . "\n";
        return self::exec(['gnuplot', '-'], $script);
    }

    /** Подпись для gnuplot: без кавычек, обратных кавычек (подстановка команд) и обратных слэшей. */
    private static function label(string $s): string {
        return \core_text::substr(trim(str_replace(['"', '`', '\\', "\n", "\r", '@'], ['', '', '', ' ', ' ', ''], $s)), 0, 80);
    }

    /**
     * Запуск программы с данными на stdin; PNG со stdout или null.
     */
    private static function exec(array $cmd, string $stdin): ?string {
        $proc = proc_open(array_merge(['timeout', '15'], $cmd), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
            sys_get_temp_dir(), ['PATH' => '/usr/bin:/bin', 'HOME' => sys_get_temp_dir()]);
        if (!is_resource($proc)) {
            return null;
        }
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $png = stream_get_contents($pipes[1], 5 * 1024 * 1024);
        $err = stream_get_contents($pipes[2], 4000);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 || strncmp((string)$png, "\x89PNG", 4) !== 0) {
            debugging('local_aiagent figure: ' . $cmd[0] . " exit $code " . $err, DEBUG_DEVELOPER);
            return null;
        }
        return $png;
    }
}
