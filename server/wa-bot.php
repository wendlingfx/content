<?php
// Wendling FX: WhatsApp group bot. Reads the WFX group through uazapi (line "lucas"), and when a message
// contains @wfx it asks the Claude API for an answer and posts it in the group, starting with "🤖 WFX:".
// Runs once a minute: ctrader-live.php (cron every minute) includes it at shutdown. Never stops that script.
// Keys live only in private/wabot-config.php (written once by /wa-bot-setup.php, never in the repo):
//   ['anthropic_key' => '...', 'uazapi_url' => 'https://...', 'uazapi_token' => '...', 'group' => '...@g.us']
// Context the bot answers from: private/wa-bot-context.md (in the repo). No account data is sent to the group.
// State: private/wa-bot-state.json (ids already seen). Status: data/wa-bot-status.json (no secrets).

(function () {
    $dir = __DIR__;
    $cfgFile = $dir . '/wabot-config.php';
    if (!is_file($cfgFile)) return;
    $cfg = @include $cfgFile;
    if (!is_array($cfg)) return;
    $pause = is_file($dir . '/pause.json') ? (json_decode((string) file_get_contents($dir . '/pause.json'), true) ?: []) : [];
    if (!empty($pause['waBotOff'])) return;
    $key = trim((string) ($cfg['anthropic_key'] ?? ''));
    $url = rtrim(trim((string) ($cfg['uazapi_url'] ?? '')), '/');
    $tok = trim((string) ($cfg['uazapi_token'] ?? ''));
    $group = (string) ($cfg['group'] ?? '120363431600460462@g.us');
    if ($key === '' || $url === '' || $tok === '') return;

    $lock = @fopen($dir . '/wa-bot.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;

    $statusFile = dirname($dir) . '/data/wa-bot-status.json';
    $prev = is_file($statusFile) ? (json_decode((string) file_get_contents($statusFile), true) ?: []) : [];
    $status = ['checked' => gmdate('Y-m-d\TH:i\Z')];
    foreach (['lastError', 'lastErrorAt', 'lastAnswerAt', 'answeredTotal'] as $k) if (isset($prev[$k])) $status[$k] = $prev[$k];

    $http = function (string $u, array $headers, array $body, int $timeout = 30) {
        $ch = curl_init($u);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers),
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)]);
        $r = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return [$c, json_decode((string) $r, true)];
    };

    // 1. Last messages of the group
    [$code, $res] = $http($url . '/message/find', ['token: ' . $tok], ['chatid' => $group, 'limit' => 25]);
    $list = [];
    if (is_array($res)) $list = $res['messages'] ?? ($res['data'] ?? (isset($res[0]) ? $res : []));
    if ($code !== 200 || !is_array($list)) {
        $status['ok'] = false; $status['error'] = 'uazapi find http ' . $code;
        @file_put_contents($statusFile, json_encode($status)); return;
    }
    $msgs = [];
    foreach ($list as $m) {
        if (!is_array($m)) continue;
        $id = (string) ($m['messageid'] ?? ($m['id'] ?? ''));
        $txt = $m['text'] ?? ($m['content'] ?? '');
        if (is_array($txt)) $txt = $txt['text'] ?? ($txt['conversation'] ?? '');
        $txt = trim((string) $txt);
        if ($id === '' || $txt === '') continue;
        $ts = (int) ($m['messageTimestamp'] ?? ($m['timestamp'] ?? 0));
        if ($ts > 20000000000) $ts = intdiv($ts, 1000);
        $who = (string) ($m['senderName'] ?? ($m['pushName'] ?? ($m['sender_name'] ?? '')));
        if (!empty($m['fromMe']) && $who === '') $who = 'Lucas';
        $msgs[] = ['id' => $id, 'ts' => $ts, 'who' => $who !== '' ? $who : 'alguém', 'text' => $txt];
    }
    usort($msgs, fn($a, $b) => $a['ts'] <=> $b['ts']);

    $stFile = $dir . '/wa-bot-state.json';
    $st = is_file($stFile) ? (json_decode((string) file_get_contents($stFile), true) ?: []) : [];
    $first = !isset($st['seen']);
    $seen = $st['seen'] ?? [];
    $todo = [];
    foreach ($msgs as $m) {
        if (isset($seen[$m['id']])) continue;
        $seen[$m['id']] = time();
        if ($first && ($m['ts'] === 0 || time() - $m['ts'] > 900)) continue; // first run: old messages are only learned
        if (strpos($m['text'], '🤖 WFX:') === 0) continue; // our own answers
        if (stripos($m['text'], '@wfx') === false) continue;
        if ($m['ts'] > 0 && time() - $m['ts'] > 1800) continue; // old mention, skip
        $todo[] = $m;
    }
    foreach ($seen as $k => $t) if (time() - (int) $t > 7 * 86400) unset($seen[$k]);
    $st['seen'] = $seen;
    file_put_contents($stFile, json_encode($st));
    $status['ok'] = true; $status['read'] = count($msgs);
    $status['mentions'] = count(array_filter($msgs, fn($m) => stripos($m['text'], '@wfx') !== false));
    $status['todo'] = count($todo); $status['raw'] = count($list);
    $status['newest'] = $msgs ? gmdate('Y-m-d\TH:i\Z', end($msgs)['ts']) : null;
    $status['fields'] = isset($list[0]) && is_array($list[0]) ? array_slice(array_keys($list[0]), 0, 40) : [];
    if (!$todo) { @file_put_contents($statusFile, json_encode($status)); return; }

    // 2. Context: fixed notes + public data
    $ctx = is_file($dir . '/wa-bot-context.md') ? (string) file_get_contents($dir . '/wa-bot-context.md') : '';
    $system = $ctx . "\n\nAgora: " . gmdate('Y-m-d H:i') . " UTC (Brasília = UTC-3).";

    foreach (array_slice($todo, -3) as $m) {
        $hist = '';
        foreach ($msgs as $h) {
            if ($h['ts'] > $m['ts']) break;
            $hist .= '[' . ($h['ts'] ? gmdate('d/m H:i', $h['ts'] - 10800) : '') . '] ' . $h['who'] . ': ' . mb_substr($h['text'], 0, 600) . "\n";
        }
        $user = "Conversa recente do grupo:\n" . $hist . "\nResponda à última mensagem que chamou @wfx (de " . $m['who'] . ").";
        [$c2, $ai] = $http('https://api.anthropic.com/v1/messages', ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01'],
            ['model' => (string) ($cfg['model'] ?? 'claude-sonnet-5-5'), 'max_tokens' => 700, 'system' => $system,
             'messages' => [['role' => 'user', 'content' => $user]]], 60);
        $answer = '';
        foreach ((array) ($ai['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $answer .= $b['text'];
        $answer = trim(preg_replace('/\s*[\x{2014}\x{2013}]\s*/u', ', ', $answer));
        $fail = function (string $why) use (&$st, &$status, $m, $stFile) {
            $status['lastError'] = $why; $status['lastErrorAt'] = gmdate('Y-m-d\TH:i\Z');
            $n = ($st['retry'][$m['id']] ?? 0) + 1; $st['retry'][$m['id']] = $n;
            if ($n < 3) unset($st['seen'][$m['id']]); // try again next minute (max 3 times)
            file_put_contents($stFile, json_encode($st));
        };
        if ($c2 !== 200 || $answer === '') { $fail('claude http ' . $c2 . ' ' . substr((string) ($ai['error']['type'] ?? ''), 0, 40)); continue; }
        [$c3] = $http($url . '/send/text', ['token: ' . $tok], ['number' => $group, 'text' => "🤖 WFX: " . $answer, 'replyid' => $m['id']]);
        if ($c3 !== 200) { $fail('uazapi send http ' . $c3); continue; }
        $status['answered'] = ($status['answered'] ?? 0) + 1; $status['answeredTotal'] = ($status['answeredTotal'] ?? 0) + 1;
        $status['lastAnswerAt'] = gmdate('Y-m-d\TH:i\Z');
    }
    @file_put_contents($statusFile, json_encode($status));
})();
