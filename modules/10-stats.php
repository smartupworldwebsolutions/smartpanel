<?php
return [
    'id' => 'stats',
    'render' => function (array $ctx): string {
        $m = [];
        foreach (@file('/proc/meminfo') ?: [] as $ln) {
            if (preg_match('/^(\\w+):\\s+(\\d+)/', $ln, $x)) $m[$x[1]] = (int)$x[2] * 1024;
        }
        $gb = fn($b) => round($b / 1073741824, 1) . ' GB';
        $disk = function (string $p) use ($gb): string {
            $t = (float)@disk_total_space($p);
            if ($t <= 0) return 'not available';
            $u = $t - (float)disk_free_space($p);
            return $gb($u) . ' / ' . $gb($t) . ' (' . round($u / $t * 100) . '%)';
        };
        $up = (int)(float)@file_get_contents('/proc/uptime');
        $cores = preg_match_all('/^processor/m', (string)@file_get_contents('/proc/cpuinfo'));
        $rows = [
            'RAM Used' => $gb(($m['MemTotal'] ?? 0) - ($m['MemAvailable'] ?? 0)) . ' / ' . $gb($m['MemTotal'] ?? 0),
            'Swap Used' => $gb(($m['SwapTotal'] ?? 0) - ($m['SwapFree'] ?? 0)) . ' / ' . $gb($m['SwapTotal'] ?? 0),
            'Sites disk (' . $ctx['base_dir'] . ')' => $disk($ctx['base_dir']),
            'Root Disk (/)' => $disk('/'),
            'CPU Load (' . $cores . ' threads)' => implode(' ', array_map(fn($v) => number_format($v, 2), sys_getloadavg() ?: [])),
            'Uptime' => intdiv($up, 86400) . 'd ' . intdiv($up % 86400, 3600) . 'h ' . intdiv($up % 3600, 60) . 'm',
        ];
        $html = '';
        foreach ($rows as $k => $v) $html .= '<div class="stat">' . htmlspecialchars($k) . '<b>' . htmlspecialchars($v) . '</b></div>';
        return '<div class="stats">' . $html . '</div>';
    },
];
