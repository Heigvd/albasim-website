<?php

declare(strict_types=1);

// Receives the contact form (src/components/contact/ContactForm.astro) and emails the message.
//
// - `GET /contact.php?token` returns a signed, single-use token: {"token": "…"}. The form's
//   script fetches one when the page loads; a message is only sent with a valid token at least
//   MIN_FILL_SECONDS old, which stops bots that post directly or instantly.
// - Called by the form's script (`Accept: application/json`), a POST answers in JSON:
//   {"ok": true}, or {"ok": false, "error": "invalid" | "token" | "limited" | "failed"}.
//   On "token" (expired or already used), the script fetches a new token and sends again.
// - Posted by the browser without JavaScript, it redirects to the thank-you or error page.
//
// Two files live on the server, outside the site folder, named after it (here for the site in
// `/sites/dev.albasim.ch`):
// - `/sites/contact-config-dev.albasim.ch.php`: the addresses and the secret, written by hand.
//   See server/contact-config.example.php and the README.
// - `/sites/contact-data-dev.albasim.ch.json`: written by this script. Recent requests per IP
//   (hashed with the secret, kept 24 hours) for the rate limits, the tokens already used, and
//   anonymous monthly counters of what happened to each submission.

ini_set('display_errors', '0');

/** Pages to redirect to without JavaScript. Keep in sync with `routes` in src/i18n/ui.ts. */
const PAGES = [
    'en' => ['sent' => '/contact/thanks/', 'error' => '/contact/error/'],
    'fr' => ['sent' => '/fr/contact/merci/', 'error' => '/fr/contact/erreur/'],
];

/** Maximum lengths, in characters. Keep in sync with the `maxlength` of the form fields. */
const MAX_LENGTHS = ['name' => 100, 'email' => 254, 'subject' => 200, 'message' => 1000];

/** Minimum time between getting a token and sending, in seconds. Keep in sync with the form. */
const MIN_FILL_SECONDS = 3;

/** How long a token stays valid, in seconds. */
const TOKEN_LIFETIME = 24 * 3600;

/** Submissions allowed from one IP address (or IPv6 network), per time window in seconds. */
const IP_LIMITS = [3600 => 3, 24 * 3600 => 5];

/** IP addresses kept for the limits. Beyond that, the least recently seen are forgotten. */
const MAX_IPS = 1000;

/** Emails the site may send in 24 hours, whoever sends them. */
const DAILY_LIMIT = 100;

/** Months of counters kept in the data file. */
const STATS_MONTHS = 6;

$site = basename(__DIR__);
$now = time();

/** The site's config, or null when the file is missing or incomplete. */
function loadConfig(string $site): ?array
{
    $file = dirname(__DIR__) . "/contact-config-$site.php";
    $config = is_file($file) ? require $file : null;
    $valid = is_array($config)
        && filter_var($config['to'] ?? '', FILTER_VALIDATE_EMAIL) !== false
        && filter_var($config['from'] ?? '', FILTER_VALIDATE_EMAIL) !== false
        && is_string($config['secret'] ?? null) && strlen($config['secret']) >= 32;
    if (!$valid) {
        error_log("contact.php: missing or invalid config file $file");
        return null;
    }
    return $config;
}

/** Signature of the token issued at `$time` with the random `$nonce`. */
function tokenSignature(int $time, string $nonce, string $secret): string
{
    return hash_hmac('sha256', "contact-token:$time.$nonce", $secret);
}

// ---- Token request ---------------------------------------------------------------------------

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['token'])) {
    header('Cache-Control: no-store');
    header('Content-Type: application/json; charset=utf-8');
    $config = loadConfig($site);
    if ($config === null) {
        http_response_code(500);
        echo json_encode(['error' => 'failed']);
        exit;
    }
    // The random part keeps the tokens of two visitors from being the same within a second.
    $nonce = bin2hex(random_bytes(8));
    echo json_encode(['token' => "$now.$nonce." . tokenSignature($now, $nonce, $config['secret'])]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit;
}

// ---- Data file -------------------------------------------------------------------------------

// Locked for the whole request, so simultaneous submissions can't slip past the limits. If it
// can't be opened, the form still works, without limits or counters: a real message is never
// lost because of it.
$dataFile = dirname(__DIR__) . "/contact-data-$site.json";
$handle = @fopen($dataFile, 'c+');
if ($handle !== false && !flock($handle, LOCK_EX)) {
    fclose($handle);
    $handle = false;
}
if ($handle === false) {
    error_log("contact.php: can't open or lock the data file $dataFile");
}
$data = $handle !== false ? json_decode((string) stream_get_contents($handle), true) : null;
$data = is_array($data) ? $data : [];

// Forget what is older than the limits and the token lifetime.
$recent = static fn (array $times, int $seconds): array => array_values(
    array_filter($times, static fn ($time): bool => is_int($time) && $time > $now - $seconds),
);
$ips = [];
foreach (is_array($data['ips'] ?? null) ? $data['ips'] : [] as $key => $times) {
    $times = $recent(is_array($times) ? $times : [], 24 * 3600);
    if ($times !== []) {
        $ips[$key] = $times;
    }
}
$data['ips'] = $ips;
$data['sent'] = $recent(is_array($data['sent'] ?? null) ? $data['sent'] : [], 24 * 3600);
$data['usedTokens'] = array_filter(
    is_array($data['usedTokens'] ?? null) ? $data['usedTokens'] : [],
    static fn ($time): bool => is_int($time) && $time > $now - TOKEN_LIFETIME,
);

// ---- Answer ----------------------------------------------------------------------------------

$wantsJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
$lang = ($_POST['lang'] ?? '') === 'fr' ? 'fr' : 'en';

/**
 * Ends the request. `$outcome` is what the visitor is told: 'sent', 'invalid', 'token',
 * 'limited' or 'failed'. `$counter` is what really happened, counted in the data file.
 */
$finish = function (string $outcome, int $status, string $counter) use (
    &$data,
    $handle,
    $now,
    $wantsJson,
    $lang,
): never {
    $month = date('Y-m', $now);
    $stats = is_array($data['stats'] ?? null) ? $data['stats'] : [];
    $stats[$month][$counter] = ($stats[$month][$counter] ?? 0) + 1;
    ksort($stats);
    $data['stats'] = array_slice($stats, -STATS_MONTHS, null, true);

    $json = json_encode($data, JSON_PRETTY_PRINT);
    if ($handle !== false) {
        // Should the data not encode, the file is left as it was rather than emptied.
        if ($json !== false) {
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $json);
            fflush($handle);
        }
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    header('Cache-Control: no-store');
    if ($wantsJson) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($outcome === 'sent' ? ['ok' => true] : ['ok' => false, 'error' => $outcome]);
    } else {
        header('Location: ' . PAGES[$lang][$outcome === 'sent' ? 'sent' : 'error'], true, 303);
    }
    exit;
};

// ---- Checks ----------------------------------------------------------------------------------

// Browsers send the page's origin with the form: refuse forms posted from other sites.
$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
$host = preg_replace('/:\d+$/', '', strtolower($_SERVER['HTTP_HOST'] ?? ''));
if ($origin !== null && strtolower((string) parse_url($origin, PHP_URL_HOST)) !== $host) {
    $finish('failed', 403, 'otherSite');
}

$config = loadConfig($site);
if ($config === null) {
    $finish('failed', 500, 'failed');
}

// Rate limit per IP address, counting every submission. The address is only stored hashed with
// the secret. IPv6 addresses are grouped by /64 network, which usually means one household.
$ip = @inet_pton($_SERVER['REMOTE_ADDR'] ?? '');
if ($ip !== false && strlen($ip) === 16) {
    $ip = str_starts_with($ip, "\0\0\0\0\0\0\0\0\0\0\xff\xff") ? substr($ip, 12) : substr($ip, 0, 8);
}
$ipKey = substr(hash_hmac('sha256', (string) $ip, $config['secret']), 0, 16);
// Only the last few times of each address are kept, and only the most recently seen addresses:
// enough to check the limits, and bots, from one address or many, can't make the file grow.
$times = [...($data['ips'][$ipKey] ?? []), $now];
unset($data['ips'][$ipKey]);
$data['ips'][$ipKey] = array_slice($times, -(max(IP_LIMITS) + 1));
$data['ips'] = array_slice($data['ips'], -MAX_IPS, null, true);
foreach (IP_LIMITS as $seconds => $max) {
    if (count($recent($data['ips'][$ipKey], $seconds)) > $max) {
        $finish('limited', 429, 'limited');
    }
}

// Only bots fill in the honeypot: pretend the message went out, and drop it.
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    $finish('sent', 200, 'honeypot');
}

// The token: "<time it was issued>.<random part>.<signature>".
$token = is_string($_POST['token'] ?? null) ? $_POST['token'] : '';
if (preg_match('/^(\d{1,12})\.([0-9a-f]{16})\.([0-9a-f]{64})$/', $token, $parts) !== 1) {
    // The form's script never sends without a token: a bot, or a visitor without JavaScript.
    $finish('token', 400, 'noToken');
}
$issued = (int) $parts[1];
if (!hash_equals(tokenSignature($issued, $parts[2], $config['secret']), $parts[3])) {
    // A forged token, or one signed with a secret that has since changed: the form's script
    // then fetches a new token and sends again.
    $finish('token', 400, 'forgedToken');
}
if ($now - $issued < MIN_FILL_SECONDS) {
    // The form's script waits long enough: only a bot sends this fast.
    $finish('token', 400, 'tooFast');
}
$tokenKey = substr(hash('sha256', $token), 0, 16);
if ($now - $issued > TOKEN_LIFETIME || isset($data['usedTokens'][$tokenKey])) {
    $finish('token', 400, 'oldToken');
}

/** A posted field as trimmed text, or '' when it is missing or not text. */
$field = static fn (string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';

$name = $field('name');
$email = $field('email');
$subject = $field('subject');
$message = str_replace(["\r\n", "\r"], "\n", $field('message'));

$valid = $name !== '' && $email !== '' && $message !== ''
    && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
foreach (['name' => $name, 'email' => $email, 'subject' => $subject, 'message' => $message] as $key => $value) {
    $valid = $valid && mb_check_encoding($value, 'UTF-8') && mb_strlen($value) <= MAX_LENGTHS[$key];
}
// One-line fields must not contain line breaks or other control characters: they end up in
// the email headers, where a line break would let a bot add its own headers.
$valid = $valid && preg_match('/[\x00-\x1F\x7F]/', $name . $email . $subject) === 0;
if (!$valid) {
    $finish('invalid', 400, 'invalid');
}

if (count($data['sent']) >= DAILY_LIMIT) {
    error_log('contact.php: daily limit of ' . DAILY_LIMIT . ' emails reached');
    $finish('limited', 429, 'dailyLimit');
}

// ---- Sending ---------------------------------------------------------------------------------

$body = "Name: $name\nEmail: $email\nLanguage: $lang\n"
    . ($subject !== '' ? "Subject: $subject\n" : '')
    . "\n$message\n";

$sent = mail(
    $config['to'],
    mb_encode_mimeheader("[$site] " . ($subject !== '' ? $subject : "Message from $name"), 'UTF-8'),
    // Email lines end with CRLF: a lone LF would be encoded as `=0A` instead of a line break.
    quoted_printable_encode(str_replace("\n", "\r\n", $body)),
    [
        'From' => mb_encode_mimeheader('AlbaSim website', 'UTF-8') . " <{$config['from']}>",
        // The visitor's address only goes here, after the checks above: answering the email
        // writes to them.
        'Reply-To' => $email,
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => 'quoted-printable',
    ],
);

if (!$sent) {
    error_log('contact.php: mail() failed');
    $finish('failed', 500, 'failed');
}
$data['sent'][] = $now;
$data['usedTokens'][$tokenKey] = $issued;
$finish('sent', 200, 'sent');
