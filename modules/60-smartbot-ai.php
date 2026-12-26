<?php
return [
    'id' => 'smartbot_ai',
    'actions' => [
        'ai_scan_anomalies' => function ($p, $ctx) {
            $useAi    = !empty($p['ask_ai']);
            $endpoint = trim((string)($p['endpoint'] ?? 'http://127.0.0.1:8080/v1/chat/completions'));
            $raw      = trim((string)shell_exec('python3 ' . escapeshellarg(dirname(__DIR__) . '/api.py') . ' anomalies 2>&1'));
            $data     = json_decode($raw, true);
            if (!is_array($data) || empty($data['ok'])) {
                return ['notice' => "Anomaly scan failed:\n" . $raw];
            }
            $an = $data['anomalies'] ?? ['status' => 'ok', 'count' => 0, 'items' => []];
            if (empty($an['items'])) {
                return ['notice' => 'Anomaly Scan: OK - no failed units, pressure spikes, or recent journal errors detected.'];
            }
            $lines = ["Anomaly Scan (" . strtoupper((string)$an['status']) . ", " . (int)$an['count'] . " finding(s)):"];
            foreach ($an['items'] as $item) {
                $lines[] = '- [' . strtoupper((string)($item['severity'] ?? 'warn')) . '] ' . ($item['summary'] ?? '');
            }
            $report = implode("\n", $lines);

            if (!$useAi) {
                return ['notice' => $report];
            }

            $payload = json_encode([
                'messages' => [
                    ['role' => 'system', 'content' => 'You are a concise Linux/WSL2 SRE assistant. Given system anomalies, prioritize the most urgent issue and give 1-2 safe diagnostic/fix commands.'],
                    ['role' => 'user', 'content' => $report],
                ],
                'temperature' => 0.2,
                'max_tokens'  => 350,
            ]);
            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 20,
            ]);
            $resp = curl_exec($ch);
            $err  = curl_error($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($resp === false || $code >= 400) {
                $msg = $err ?: "HTTP $code";
                return ['notice' => $report . "\n\n(Local AI unreachable: $msg)"];
            }
            $aiData = json_decode($resp, true);
            $aiText = trim((string)($aiData['choices'][0]['message']['content'] ?? $resp));
            return ['notice' => $report . "\n\nAI Triage:\n" . $aiText];
        },
        'ai_analyze_log' => function ($p, $ctx) {
            $unit     = preg_replace('/[^a-zA-Z0-9_.@-]/', '', (string)($p['unit'] ?? ''));
            $endpoint = trim((string)($p['endpoint'] ?? 'http://127.0.0.1:8080/v1/chat/completions'));
            if ($unit === '') {
                return ['notice' => 'Pick a service unit to analyze.'];
            }
            $logs = trim((string)shell_exec('sudo -n journalctl -u ' . escapeshellarg($unit) . ' -n 40 --no-pager 2>&1'));
            if ($logs === '') {
                return ['notice' => "No recent logs found for $unit."];
            }

            $payload = json_encode([
                'messages' => [
                    ['role' => 'system', 'content' => 'You are a concise Linux/WSL2 SRE assistant. Identify the root cause of any error or crash in the log and give the single safest fix command.'],
                    ['role' => 'user', 'content' => "Service: $unit\n\nRecent logs:\n$logs"],
                ],
                'temperature' => 0.2,
                'max_tokens'  => 400,
            ]);

            $ch = curl_init($endpoint);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 20,
            ]);
            $resp = curl_exec($ch);
            $err  = curl_error($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($resp === false || $code >= 400) {
                $msg = $err ?: "HTTP $code from $endpoint";
                return ['notice' => "Local AI unreachable ($msg). Ensure SmartBot/llama.cpp server is running on $endpoint."];
            }

            $data = json_decode($resp, true);
            $text = $data['choices'][0]['message']['content'] ?? $resp;
            return ['notice' => "AI Analysis ($unit):\n" . trim((string)$text)];
        },
    ],
    'render' => function (): string {
        $ignore = ['chronyd.service', 'dbus-org.freedesktop.resolve1.service', 'syslog.service'];
        $units = [];
        foreach (glob('/etc/systemd/system/*.service') ?: [] as $f) {
            $name = basename($f);
            if (strpos($name, '@') === false && !in_array($name, $ignore, true)) {
                $units[$name] = true;
            }
        }
        if (panel_units(['mariadb.service'])) {
            $units['mariadb.service'] = true;
        }
        ksort($units);

        $opts = '';
        foreach (array_keys($units) as $u) {
            $sel = ($u === 'smartbot.service') ? ' selected' : '';
            $opts .= '<option value="' . htmlspecialchars($u) . '"' . $sel . '>' . htmlspecialchars($u) . '</option>';
        }

        return '<h3>SmartBot Local AI - Anomaly Engine &amp; Log Analyzer</h3>'
            . '<div class="card" style="margin-bottom:10px">'
            . '<form method="post" class="row">'
            . '<input type="hidden" name="action" value="ai_scan_anomalies">'
            . '<label style="display:flex;align-items:center;gap:6px"><input type="checkbox" name="ask_ai" value="1"> Include AI triage</label>'
            . '<label>Endpoint<input type="text" name="endpoint" value="http://127.0.0.1:8080/v1/chat/completions" style="width:280px"></label>'
            . '<button type="submit">Run Anomaly Scan</button>'
            . '</form></div>'
            . '<div class="card">'
            . '<form method="post" class="row">'
            . '<input type="hidden" name="action" value="ai_analyze_log">'
            . '<label>Service<select name="unit" style="background:#0f172a;border:1px solid #475569;color:#e2e8f0;border-radius:6px;padding:5px 8px;font-size:12px">' . $opts . '</select></label>'
            . '<label>Endpoint<input type="text" name="endpoint" value="http://127.0.0.1:8080/v1/chat/completions" style="width:280px"></label>'
            . '<button type="submit">Analyze Last 40 Lines</button>'
            . '</form></div>';
    },
];
