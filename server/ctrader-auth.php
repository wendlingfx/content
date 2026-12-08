<?php
// Wendling FX: one-click re-authorisation of the cTrader Open API token used by private/ctrader-live.php.
// Step 1: open https://wendlingfx.com/ctrader-auth.php : saves a one-time state and sends you to cTrader to log in and allow.
// Step 2: cTrader sends you back here with ?code=...&state=... : the code is exchanged for new tokens, which are written to
//         private/ctrader-tokens.json in the format ctrader-live.php reads. No token is ever shown on screen.
// The redirect URI https://wendlingfx.com/ctrader-auth.php must be listed in the app on openapi.ctrader.com.
// Keys come from private/ctrader.php (client_id, client_secret); nothing secret is stored in this file.

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$priv     = __DIR__ . '/private';
$cfg      = require $priv . '/ctrader.php';
$tokFile  = $priv . '/ctrader-tokens.json';
$stFile   = $priv . '/ctrader-auth-state.json';
$redirect = 'https://wendlingfx.com/ctrader-auth.php';

function page(string $msg): void {
    echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>WFX cTrader</title>'
       . '<body style="font-family:system-ui;background:#0a0a0a;color:#f5f5f5;display:grid;place-items:center;min-height:90vh">'
       . '<p style="font-size:20px;max-width:520px;text-align:center">' . htmlspecialchars($msg) . '</p></body>';
    exit;
}

$cid = trim((string) ($cfg['client_id'] ?? '')); $sec = trim((string) ($cfg['client_secret'] ?? ''));
if ($cid === '' || $sec === '') page('Configuração do cTrader incompleta no servidor.');

if (!isset($_GET['code'])) {
    $state = bin2hex(random_bytes(16));
    file_put_contents($stFile, json_encode(['state' => $state, 'at' => time()])); @chmod($stFile, 0600);
    header('Location: https://id.ctrader.com/my/settings/openapi/grantingaccess/?client_id=' . rawurlencode($cid)
         . '&redirect_uri=' . rawurlencode($redirect) . '&scope=accounts&product=web&state=' . $state);
    exit;
}

$st = is_file($stFile) ? (json_decode((string) file_get_contents($stFile), true) ?: []) : [];
@unlink($stFile);
// cTrader may not echo state back: then the fresh state file (started here less than 15 min ago) is the guard.
$back = (string) ($_GET['state'] ?? '');
if (($st['state'] ?? '') === '' || ($back !== '' && !hash_equals((string) $st['state'], $back)) || time() - (int) ($st['at'] ?? 0) > 900)
    page('Link expirado. Abra de novo wendlingfx.com/ctrader-auth.php.');

$url = 'https://openapi.ctrader.com/apps/token?grant_type=authorization_code&code=' . rawurlencode((string) $_GET['code'])
     . '&redirect_uri=' . rawurlencode($redirect) . '&client_id=' . rawurlencode($cid) . '&client_secret=' . rawurlencode($sec);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
$res = json_decode((string) curl_exec($ch), true) ?: [];
curl_close($ch);
$access = (string) ($res['accessToken'] ?? $res['access_token'] ?? '');
$refresh = (string) ($res['refreshToken'] ?? $res['refresh_token'] ?? '');
if ($access === '') page('O cTrader não devolveu o acesso (' . substr((string) ($res['description'] ?? $res['errorCode'] ?? 'erro'), 0, 80) . '). Tente de novo.');

// Same shape ctrader-live.php writes; account_id 0 makes it look the account up again on the next run (every minute).
file_put_contents($tokFile, json_encode(['access_token' => $access, 'refresh_token' => $refresh, 'account_id' => 0, 'login' => '',
    'cfg' => sha1(trim((string) ($cfg['access_token'] ?? '')))]));
@chmod($tokFile, 0600);
page('Pronto. O site volta a ler a conta cTrader em até 1 minuto. Pode fechar esta página.');
