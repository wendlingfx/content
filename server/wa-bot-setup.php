<?php
// Wendling FX: one-time setup of the WhatsApp group bot. Lucas opens https://wendlingfx.com/wa-bot-setup.php,
// pastes the keys himself, and this page writes private/wabot-config.php (outside the repo). Once that file
// exists the page refuses any change; to redo it, delete private/wabot-config.php on the server first.
$cfgFile = __DIR__ . '/private/wabot-config.php';
header('Content-Type: text/html; charset=utf-8');
$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES);
echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>WFX bot</title>'
   . '<body style="font-family:system-ui;max-width:520px;margin:40px auto;padding:0 16px">';
if (is_file($cfgFile)) { echo '<h2>Bot já configurado.</h2><p>Nada foi alterado.</p>'; exit; }
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $k = trim((string) ($_POST['anthropic_key'] ?? ''));
    $u = rtrim(trim((string) ($_POST['uazapi_url'] ?? '')), '/');
    $t = trim((string) ($_POST['uazapi_token'] ?? ''));
    if (strpos($k, 'sk-ant-') !== 0 || !preg_match('~^https://[^\s/]+~', $u) || strlen($t) < 10) {
        echo '<p style="color:#b00">Confira os três campos (a chave começa com sk-ant-, a URL com https://).</p>';
    } else {
        $ch = curl_init($u . '/instance/status');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['token: ' . $t]]);
        $r = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($c !== 200) { echo '<p style="color:#b00">A uazapi não aceitou a URL ou o token (HTTP ' . $h($c) . '). Nada foi salvo.</p>'; }
        else {
            if (!is_dir(__DIR__ . '/private')) mkdir(__DIR__ . '/private', 0755, true);
            $php = "<?php\nreturn " . var_export(['anthropic_key' => $k, 'uazapi_url' => $u, 'uazapi_token' => $t,
                'group' => '120363431600460462@g.us', 'model' => 'claude-sonnet-5-5'], true) . ";\n";
            file_put_contents($cfgFile, $php); @chmod($cfgFile, 0600);
            echo '<h2>Pronto.</h2><p>O bot começa a ler o grupo no próximo minuto. Escreva <b>@wfx</b> e a pergunta no grupo.</p>'; exit;
        }
    }
}
echo '<h2>Bot do grupo WFX</h2><form method="post">'
   . '<p>Chave da API Anthropic<br><input name="anthropic_key" type="password" style="width:100%" autocomplete="off"></p>'
   . '<p>URL do servidor uazapi<br><input name="uazapi_url" placeholder="https://..." style="width:100%"></p>'
   . '<p>Token da instância (linha lucas)<br><input name="uazapi_token" type="password" style="width:100%" autocomplete="off"></p>'
   . '<p><button style="padding:10px 18px">Salvar</button></p></form>';
