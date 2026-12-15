<?php
/**
 * genero-status.php
 */

header('Cache-Control: max-age=0, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
header('Content-Type: text/plain; charset=utf-8');

function exitWithError(string $message): void
{
  http_response_code(503);
  echo $message . PHP_EOL;
  exit;
}

if (! is_readable($bootstrap = __DIR__ . '/wp-config.php')) {
  exitWithError('Filesystem not found.');
}

// Minimally bootstrap WordPress
define('WP_INSTALLING', TRUE);
define('WP_SETUP_CONFIG', TRUE);
define('SHORTINIT', TRUE);
include_once $bootstrap;

// Optionally authenticate the HTTP request
if (defined('STATUS_API_KEY') && STATUS_API_KEY) {
  $user = $_SERVER['PHP_AUTH_USER'] ?? null;
  $pass = $_SERVER['PHP_AUTH_PW'] ?? null;
  if (! hash_equals((string) STATUS_API_KEY, "$user:$pass")) {
    header('WWW-Authenticate: Basic realm="genero"');
    http_response_code(401);
    echo 'Not allowed' . PHP_EOL;
    exit;
  }
}

// Validate WordPress environment variable
if (defined('WP_ENV') && WP_ENV !== 'production') {
  exitWithError(sprintf('In "%s" mode', WP_ENV));
}

// Validate database connection
if (! $wpdb->db_connect(false)) {
  exitWithError('Database is down');
}

/** @var WP_Object_Cache $wp_object_cache */
global $wp_object_cache;

// Validate redis-cache plugin can connect to redis
if (method_exists($wp_object_cache, 'redis_status') && ! $wp_object_cache->redis_status()) {
  exitWithError('Redis cant connect');
}
// Validate wp-redis plugin can connect to redis
if (isset($wp_object_cache->is_redis_connected) && ! $wp_object_cache->is_redis_connected) {
  exitWithError('Redis cant connect');
}

// Hit the local origin directly (bypass any CDN/edge in the path) while
// preserving the public Host header so nginx vhost routing still resolves.
$host = strtolower((string) parse_url(WP_HOME, PHP_URL_HOST));
if ($host === '' || preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*$/', $host) !== 1) {
  exitWithError('Invalid host');
}
$scheme = parse_url(WP_HOME, PHP_URL_SCHEME);
$scheme = in_array($scheme, ['http', 'https'], true) ? $scheme : 'https';
$loopback = "{$scheme}://127.0.0.1";
$context = stream_context_create([
  'http' => [
    'timeout' => 5,
    'header' => "Host: {$host}\r\nUser-Agent: genero-healthcheck\r\n",
    'ignore_errors' => true,
  ],
  'ssl' => [
    'verify_peer' => false,
    'verify_peer_name' => false,
    'peer_name' => $host,
    'SNI_enabled' => true,
  ],
]);

// Validate there's no "noindex" tag on the frontpage
$content = @file_get_contents("{$loopback}/", false, $context);
if ($content === false) {
  exitWithError('Frontpage cannot be reached');
}
if (preg_match('~<meta[^>]+robots[^>]+noindex~', $content) !== 0) {
  exitWithError('Meta robots has noindex');
}
if (preg_match('~<body~', $content) === false) {
  exitWithError('Corrupt HTML');
}

// Validate robots.txt doesn't disallow everything for all crawlers. A
// "Disallow: /" for a named bot (e.g. Cloudflare's managed AI-crawler
// block) is fine; only one in a "User-agent: *" group hides the site.
$content = (string) @file_get_contents("{$loopback}/robots.txt", false, $context);
$agents = [];
$inRules = false;
foreach (preg_split('~\R~', $content) as $line) {
  $line = trim(preg_replace('~#.*~', '', $line));
  if (! preg_match('~^([a-z-]+)\h*:\h*(.*)$~i', $line, $match)) {
    continue;
  }
  $field = strtolower($match[1]);
  if ($field === 'user-agent') {
    // A User-agent after rules starts a new group.
    if ($inRules) {
      $agents = [];
      $inRules = false;
    }
    $agents[] = trim($match[2]);
    continue;
  }
  $inRules = true;
  if ($field === 'disallow' && trim($match[2]) === '/' && in_array('*', $agents, true)) {
    exitWithError('robots.txt disallow /');
  }
}

// Everything passed.
http_response_code(200);
header('Content-Type: text/plain; charset=utf-8');
echo 'OK' . PHP_EOL;
