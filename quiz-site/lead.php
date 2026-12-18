<?php
/*
 * Приём заявок с квиза «Почерк Крыма».
 * Заявка уходит на почту и/или в Telegram и сохраняется в leads/leads.csv.
 *
 * ===== НАСТРОЙКИ — заполни нужное =====
 */
$EMAIL_TO       = '';   // почта для заявок, например 'zakaz@mail.ru'. Пусто — письмо не отправляется
$TG_BOT_TOKEN   = '';   // токен Telegram-бота от @BotFather. Пусто — в Telegram не отправляется
$TG_CHAT_ID     = '';   // твой chat id (узнать: напиши боту @userinfobot)
$SAVE_TO_CSV    = true; // сохранять все заявки в файл leads/leads.csv
/* ===================================== */

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'method']);
    exit;
}

$raw  = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) $data = $_POST;

function field($data, $key, $max = 200) {
    $v = isset($data[$key]) ? trim((string)$data[$key]) : '';
    $v = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v);
    return mb_substr($v, 0, $max);
}

$lead = [
    'date'    => date('d.m.Y H:i'),
    'name'    => field($data, 'name', 100),
    'phone'   => field($data, 'phone', 30),
    'channel' => field($data, 'channel', 30),
    'who'     => field($data, 'who', 100),
    'gift'    => field($data, 'gift', 100),
    'city'    => field($data, 'city', 100),
    'page'    => field($data, 'page', 300),
];

// защита от ботов: скрытое поле должно быть пустым
if (field($data, 'website') !== '') { echo json_encode(['ok' => true]); exit; }

$digits = preg_replace('/\D/', '', $lead['phone']);
if ($lead['name'] === '' || strlen($digits) < 11) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'validation']);
    exit;
}

$text = "🎁 Новая заявка с квиза «Почерк Крыма»\n\n"
      . "Имя: {$lead['name']}\n"
      . "Телефон: {$lead['phone']}\n"
      . "Куда отправить подборку: {$lead['channel']}\n"
      . "Для кого подарок: {$lead['who']}\n"
      . "Какой подарок: {$lead['gift']}\n"
      . "Город доставки: {$lead['city']}\n"
      . "Дата: {$lead['date']}\n"
      . "Страница: {$lead['page']}";

$sent = [];

// 0. Meta Conversions API (настройки в meta-config.php)
$META_PIXEL_ID = $META_ACCESS_TOKEN = $META_TEST_CODE = '';
if (file_exists(__DIR__ . '/meta-config.php')) require __DIR__ . '/meta-config.php';
if ($META_PIXEL_ID !== '' && $META_ACCESS_TOKEN !== '') {
    $h = function ($v) { return $v === '' ? null : hash('sha256', mb_strtolower(trim($v), 'UTF-8')); };
    $phoneNorm = preg_replace('/^8/', '7', $digits);
    $firstName = preg_split('/\s+/u', $lead['name'])[0] ?? '';
    $cityNorm  = preg_replace('/\s+/u', '', $lead['city']);
    $userData = array_filter([
        'ph' => [$h($phoneNorm)],
        'fn' => $firstName !== '' ? [$h($firstName)] : null,
        'ct' => $cityNorm !== '' ? [$h($cityNorm)] : null,
        'country' => [$h('ru')],
        'client_ip_address' => $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? null,
        'client_user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        'fbp' => $_COOKIE['_fbp'] ?? null,
        'fbc' => $_COOKIE['_fbc'] ?? null,
    ]);
    if (isset($userData['client_ip_address'])) $userData['client_ip_address'] = trim(explode(',', $userData['client_ip_address'])[0]);
    $event = [
        'event_name' => 'Lead',
        'event_time' => time(),
        'event_id' => preg_replace('/[^a-zA-Z0-9_-]/', '', field($data, 'event_id', 64)),
        'action_source' => 'website',
        'event_source_url' => $lead['page'],
        'user_data' => $userData,
        'custom_data' => array_filter(['content_name' => $lead['gift'], 'content_category' => $lead['who']]),
    ];
    $body = ['data' => [$event]];
    if ($META_TEST_CODE !== '') $body['test_event_code'] = $META_TEST_CODE;
    $url = 'https://graph.facebook.com/v23.0/' . rawurlencode($META_PIXEL_ID) . '/events?access_token=' . rawurlencode($META_ACCESS_TOKEN);
    $json = json_encode($body, JSON_UNESCAPED_UNICODE);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        $res = curl_exec($ch);
        curl_close($ch);
    } else {
        $res = @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => $json, 'timeout' => 10]]));
    }
    $sent['meta'] = $res !== false && strpos((string)$res, 'events_received') !== false;
}

// 1. Почта
if ($EMAIL_TO !== '') {
    $host    = preg_replace('/[^a-z0-9.\-]/i', '', $_SERVER['HTTP_HOST'] ?? 'site.ru');
    $host    = preg_replace('/^www\./i', '', $host);
    $subject = '=?UTF-8?B?' . base64_encode('Новая заявка с квиза: ' . $lead['name']) . '?=';
    $headers = "From: =?UTF-8?B?" . base64_encode('Квиз Почерк Крыма') . "?= <noreply@{$host}>\r\n"
             . "MIME-Version: 1.0\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "Content-Transfer-Encoding: 8bit";
    $sent['email'] = @mail($EMAIL_TO, $subject, $text, $headers);
}

// 2. Telegram
if ($TG_BOT_TOKEN !== '' && $TG_CHAT_ID !== '') {
    $url = "https://api.telegram.org/bot{$TG_BOT_TOKEN}/sendMessage";
    $payload = http_build_query(['chat_id' => $TG_CHAT_ID, 'text' => $text]);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        $res = curl_exec($ch);
        curl_close($ch);
    } else {
        $res = @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $payload, 'timeout' => 10]]));
    }
    $sent['telegram'] = $res !== false && strpos((string)$res, '"ok":true') !== false;
}

// 3. Таблица заявок (открывается в Excel)
if ($SAVE_TO_CSV) {
    $dir = __DIR__ . '/leads';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    if (!file_exists($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
    if (!file_exists($dir . '/index.html')) @file_put_contents($dir . '/index.html', '');
    $file  = $dir . '/leads.csv';
    $isNew = !file_exists($file);
    $fp = @fopen($file, 'a');
    if ($fp) {
        flock($fp, LOCK_EX);
        if ($isNew) {
            fwrite($fp, "\xEF\xBB\xBF"); // чтобы Excel понял кириллицу
            fputcsv($fp, ['Дата', 'Имя', 'Телефон', 'Канал', 'Для кого', 'Подарок', 'Город', 'Страница'], ';');
        }
        $csvLead = $lead;
        $csvLead['phone'] = preg_replace('/^\+7/', '8', $csvLead['phone']); // Excel не путает с формулой
        $row = array_map(function ($v) { return preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v; }, array_values($csvLead));
        fputcsv($fp, $row, ';');
        flock($fp, LOCK_UN);
        fclose($fp);
        $sent['csv'] = true;
    }
}

echo json_encode(['ok' => true, 'sent' => $sent], JSON_UNESCAPED_UNICODE);
