<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Direct High-Performance Database Synchronization Bridge for Aksaventra CBT.
 * Synchronizes Moodle categories, courses, classes (cohorts), students (mdl_user),
 * question bank (mdl_question), and CBT exams (mdl_cbt / mdl_quiz) directly into
 * the MariaDB / MySQL or PostgreSQL aksaventra_cbt database used by Next.js.
 *
 * @package    mod_cbt
 * @copyright  2026 Aksaventra
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

if (!defined('CLI_SCRIPT')) {
    define('CLI_SCRIPT', true);
}

// Detect direct CLI invocation BEFORE config.php loads (guards against chdir or relative paths)
$entry_script = isset($_SERVER['SCRIPT_FILENAME']) ? (string)$_SERVER['SCRIPT_FILENAME'] : '';
$entry_real = $entry_script !== '' ? realpath($entry_script) : false;
$self_real = realpath(__FILE__);
$is_direct_cli = (
    PHP_SAPI === 'cli'
    && !defined('CBT_SYNC_INCLUDED')
    && (
        ($entry_real !== false && $self_real !== false && $entry_real === $self_real)
        || basename($entry_script) === basename(__FILE__)
    )
);

$sync_help_text = "Aksaventra CBT Synchronization Bridge (HTTP Webhook Remote & Direct MariaDB / PostgreSQL).

Opsi Mode Remote (Next.js di server berbeda, TANPA koneksi database langsung):
  -h, --help                   Tampilkan bantuan ini.
      --remote                 Trigger sinkronisasi lintas server via HTTP/HTTPS Webhook ke Next.js
      --via-webhook            (alias dari --remote). Tidak memerlukan koneksi DB maupun PHP di Next.js.
      --portal-url=<URL>       URL server Next.js (default: ambil dari config mod_cbt/portal_url).
      --webhook-secret=<KEY>   Secret webhook (default: ambil dari config mod_cbt/webhook_secret).
      --http-timeout=<SEC>     Timeout HTTP webhook dalam detik (default: 60).
      --insecure               Abaikan verifikasi SSL self-signed untuk pengujian internal.

Opsi Koneksi Database CBT Langsung (Single-Server / Remote DB via LAN/VPN/Tunnel):
      --db-url=<URL>           DSN URL lengkap database CBT remote/lokal, contoh:
                               postgresql://user:pass@127.0.0.1:5433/aksaventra_cbt?sslmode=prefer
                               mysql://user:pass@10.0.0.5:3306/aksaventra_cbt?ssl-mode=REQUIRED
      --db-driver=<DRIVER>     Driver database: mariadb, mysql, postgresql, atau pgsql.
      --db-host=<HOST>         Host/IP database CBT remote atau lokal.
      --db-port=<PORT>         Port database (default: 3306 untuk MariaDB, 5432 untuk PostgreSQL).
      --db-name=<NAME>         Nama database CBT target (default: aksaventra_cbt).
      --db-user=<USER>         Username database CBT target.
      --db-pass=<PASS>         Password database CBT target.
      --db-sslmode=<MODE>      Mode TLS/SSL (disable, prefer, require, verify-ca, verify-full).
      --db-ssl-ca=<PATH>       Path sertifikat CA TLS untuk koneksi remote DB terenkripsi.
      --db-schema=<SCHEMA>     Schema PostgreSQL target (default: public).
      --db-timeout=<SECONDS>   Batas waktu koneksi TCP dalam detik (default: 15).
      --env-file=<PATH>        Path file .env Aksaventra CBT (opsional).
      --skip-create-db         Lewati CREATE DATABASE (berguna untuk managed/remote DB terbatas).
      --save-config            Simpan konfigurasi (portal_url/webhook_secret atau remote DB) ke mod_cbt.

Environment Variables yang didukung:
  CBT_DB_URL / CBT_DATABASE_URL, CBT_DB_DRIVER, CBT_DB_HOST, CBT_DB_PORT, CBT_DB_NAME,
  CBT_DB_USER, CBT_DB_PASS, CBT_DB_SSLMODE, CBT_DB_SSL_CA, CBT_DB_SCHEMA,
  CBT_DB_TIMEOUT, CBT_DB_SKIP_CREATE, CBT_ENV_PATH.
";

// Fast-path --help / -h before booting Moodle config.php (works even without DB)
if ($is_direct_cli && !empty($_SERVER['argv']) && is_array($_SERVER['argv'])) {
    foreach (array_slice($_SERVER['argv'], 1) as $raw_arg) {
        if ($raw_arg === '--help' || $raw_arg === '-h') {
            echo $sync_help_text;
            exit(0);
        }
    }
}

// Locate config.php if not already loaded (e.g. when invoked standalone vs included from autoconfig.php)
if (!defined('MOODLE_INTERNAL')) {
    $config_paths = [
        __DIR__ . '/../../../../config.php',
        __DIR__ . '/../../../config.php',
        dirname(dirname(dirname(__DIR__))) . '/config.php',
    ];

    $loaded = false;
    foreach ($config_paths as $p) {
        if (file_exists($p)) {
            require_once($p);
            $loaded = true;
            break;
        }
    }

    if (!$loaded) {
        fwrite(STDERR, "Error: config.php Moodle tidak ditemukan.\n");
        exit(1);
    }
}

require_once($CFG->libdir . '/clilib.php');

global $DB, $CFG;

$cli_db_options = [];
if ($is_direct_cli) {
    list($parsed_cli, $unrecognized) = cli_get_params(
        [
            'help' => false,
            'remote' => false,
            'via-webhook' => false,
            'portal-url' => null,
            'webhook-secret' => null,
            'http-timeout' => null,
            'insecure' => false,
            'db-url' => null,
            'db-driver' => null,
            'db-host' => null,
            'db-port' => null,
            'db-name' => null,
            'db-user' => null,
            'db-pass' => null,
            'db-sslmode' => null,
            'db-ssl-ca' => null,
            'db-schema' => null,
            'db-timeout' => null,
            'env-file' => null,
            'skip-create-db' => false,
            'save-config' => false,
        ],
        [
            'h' => 'help',
        ]
    );

    if (!empty($unrecognized)) {
        $unrecognized_str = implode("\n  ", $unrecognized);
        cli_error(get_string('cliunknowoption', 'admin', $unrecognized_str));
    }

    if (!empty($parsed_cli['help'])) {
        cli_writeln($sync_help_text);
        exit(0);
    }

    // Remote HTTP Webhook mode: trigger Next.js to pull master data via REST API (mod_cbt_sync_master)
    if (!empty($parsed_cli['remote']) || !empty($parsed_cli['via-webhook'])) {
        $portal_url = (is_string($parsed_cli['portal-url']) && trim($parsed_cli['portal-url']) !== '')
            ? rtrim(trim($parsed_cli['portal-url']), '/')
            : rtrim(trim((string)(get_config('mod_cbt', 'portal_url') ?: '')), '/');

        $webhook_secret = (is_string($parsed_cli['webhook-secret']) && trim($parsed_cli['webhook-secret']) !== '')
            ? trim($parsed_cli['webhook-secret'])
            : trim((string)(get_config('mod_cbt', 'webhook_secret') ?: 'aksaventra_sync_secret_2026'));

        if ($portal_url === '') {
            fwrite(STDERR, "Error: portal_url belum dikonfigurasi. Jalankan autoconfig.php --portal-url=https://DOMAIN_NEXTJS --remote atau berikan --portal-url=...\n");
            exit(1);
        }

        if (!empty($parsed_cli['save-config']) && function_exists('set_config')) {
            set_config('portal_url', $portal_url, 'mod_cbt');
            set_config('nextjs_url', $portal_url . '/exam', 'mod_cbt');
            set_config('webhook_secret', $webhook_secret, 'mod_cbt');
        }

        if (!function_exists('curl_init')) {
            fwrite(STDERR, "Error: Ekstensi PHP curl belum aktif. Diperlukan untuk mode --remote webhook.\n");
            exit(1);
        }

        $http_timeout = 60;
        if (is_string($parsed_cli['http-timeout']) && is_numeric($parsed_cli['http-timeout'])) {
            $http_timeout = max(5, (int)$parsed_cli['http-timeout']);
        }

        $admin_user = function_exists('get_admin') ? get_admin() : null;
        $admin_id = ($admin_user && !empty($admin_user->id)) ? (int)$admin_user->id : 2;

        $webhook_endpoint = $portal_url . '/api/sync/moodle-webhook';
        $payload = json_encode([
            'entity' => 'all',
            'action' => 'manual',
            'objectId' => $admin_id,
            'extra' => [
                'source' => 'moodle_cli_sync_remote',
                'fullSync' => true,
            ],
            'timestamp' => time(),
        ]);

        $ch = curl_init($webhook_endpoint);
        $curl_opts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => min(15, $http_timeout),
            CURLOPT_TIMEOUT => $http_timeout,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Moodle-Webhook-Secret: ' . $webhook_secret,
            ],
        ];
        if (!empty($parsed_cli['insecure'])) {
            $curl_opts[CURLOPT_SSL_VERIFYPEER] = false;
            $curl_opts[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        curl_setopt_array($ch, $curl_opts);

        $raw_response = curl_exec($ch);
        $curl_errno = curl_errno($ch);
        $curl_error = curl_error($ch);
        $http_status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($curl_errno !== 0) {
            fwrite(STDERR, "Error Webhook Remote ({$webhook_endpoint}): [{$curl_errno}] {$curl_error}\n");
            exit(1);
        }

        $decoded_resp = json_decode((string)$raw_response, true);
        $ok = ($http_status >= 200 && $http_status < 300);

        $result = [
            'success' => $ok,
            'mode' => 'remote_webhook',
            'endpoint' => $webhook_endpoint,
            'http_status' => $http_status,
            'config_saved' => !empty($parsed_cli['save-config']),
            'response' => ($decoded_resp !== null) ? $decoded_resp : trim((string)$raw_response),
            'timestamp' => time(),
        ];

        cli_writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        exit($ok ? 0 : 1);
    }

    $cli_db_options = $parsed_cli;
}

if (!function_exists('generate_uuid_v4')) {
    function generate_uuid_v4(): string {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40); // version 4
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80); // variant RFC 4122
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}

if (!function_exists('clean_moodle_question_html')) {
function clean_moodle_question_html(string $raw_html, string $filearea = 'questiontext', int $itemid = 0): string {
    global $DB;
    $html = trim($raw_html);
    if ($html === '') {
        return '';
    }

    // 1. Resolve @@PLUGINFILE@@/<filename> into inline data:<mimetype>;base64,... from Moodle file storage
    if (strpos($html, '@@PLUGINFILE@@/') !== false && $itemid > 0 && function_exists('get_file_storage')) {
        try {
            $fs = get_file_storage();
            $file_records = $DB->get_records_select(
                'files',
                "component = 'question' AND filearea = ? AND itemid = ? AND filename <> '.'",
                [$filearea, $itemid],
                'id ASC',
                'id, filename, mimetype, filesize'
            );
            foreach ($file_records as $frec) {
                $fname = (string)$frec->filename;
                if ($fname === '' || (int)$frec->filesize > 2097152) {
                    continue;
                }
                $stored = $fs->get_file_by_id((int)$frec->id);
                if ($stored) {
                    $content = $stored->get_content();
                    if ($content !== false && $content !== '') {
                        $mime = !empty($frec->mimetype) ? (string)$frec->mimetype : 'image/jpeg';
                        $data_uri = 'data:' . $mime . ';base64,' . base64_encode($content);
                        $html = str_replace(
                            ['@@PLUGINFILE@@/' . $fname, '@@PLUGINFILE@@/' . rawurlencode($fname)],
                            $data_uri,
                            $html
                        );
                    }
                }
            }
        } catch (Throwable $e) {
            // Ignore file storage resolution errors
        }
    }

    // 2. Convert <br>, </p>, </div> to newlines and strip noisy wrapper tags (<div>, <span>, <p>, <font>)
    $html = preg_replace('/<br\s*\/?>/i', "\n", $html) ?? $html;
    $html = preg_replace('/<\/(?:p|div|li|h[1-6])>/i', "\n", $html) ?? $html;
    $html = preg_replace('/<!--[\s\S]*?-->/', '', $html) ?? $html;
    $html = preg_replace('/<\/?(?:div|span|p|font|o:p|center|section|article)(?:\s[^>]*)?>/i', '', $html) ?? $html;

    // 3. Clean obsolete attributes on <img> tags (border="0", align="bottom")
    $html = preg_replace('/\s+(?:border|align|hspace|vspace)="[^"]*"/i', '', $html) ?? $html;

    // 4. Decode HTML entities (&nbsp;, &amp;, &deg;, etc.)
    $html = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $html = str_replace("\xC2\xA0", ' ', $html);

    // 5. Collapse excessive whitespace per line
    $lines = array_map(fn($l) => trim((string)(preg_replace('/[ \t]+/', ' ', $l) ?? $l)), explode("\n", $html));
    $html = trim((string)(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? implode("\n", $lines)));

    return $html;
}
}

/**
 * Parse a Next.js .env file into a simple key => value map (strips surrounding quotes).
 */
if (!function_exists('parse_cbt_dotenv_file')) {
function parse_cbt_dotenv_file(string $path): array {
    if (!is_file($path) || !is_readable($path)) {
        return [];
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return [];
    }
    $vars = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || $trimmed[0] === '#') {
            continue;
        }
        $eq = strpos($trimmed, '=');
        if ($eq === false) {
            continue;
        }
        $key = trim(substr($trimmed, 0, $eq));
        $val = trim(substr($trimmed, $eq + 1));
        if ($key === '') {
            continue;
        }
        if (strlen($val) >= 2 && (
            ($val[0] === '"' && $val[strlen($val) - 1] === '"') ||
            ($val[0] === "'" && $val[strlen($val) - 1] === "'")
        )) {
            $val = substr($val, 1, -1);
        }
        $vars[$key] = $val;
    }
    return $vars;
}
}

if (!function_exists('is_cbt_remote_db_host')) {
    function is_cbt_remote_db_host(string $host): bool {
        $norm = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        return !in_array($norm, ['', 'localhost', '127.0.0.1', '::1'], true);
    }
}

/**
 * Resolve Aksaventra CBT database target dynamically across Local & Remote MariaDB / PostgreSQL.
 */
if (!function_exists('resolve_cbt_db_target')) {
function resolve_cbt_db_target(object $cfg, array $cli_opts = []): array {
    $cli_str = static function (string $key) use ($cli_opts): string {
        if (!array_key_exists($key, $cli_opts) || $cli_opts[$key] === null || $cli_opts[$key] === false) {
            return '';
        }
        return trim((string)$cli_opts[$key]);
    };
    $cli_has = static function (string $key) use ($cli_opts): bool {
        return array_key_exists($key, $cli_opts) && $cli_opts[$key] !== null && $cli_opts[$key] !== false;
    };
    $plugin_cfg = static function (string $key): string {
        if (!function_exists('get_config')) {
            return '';
        }
        $val = get_config('mod_cbt', $key);
        return ($val !== false && $val !== null) ? trim((string)$val) : '';
    };

    $cli_url = $cli_str('db-url');
    $cli_driver = $cli_str('db-driver');
    $env_url = trim((string)(getenv('CBT_DB_URL') ?: (getenv('CBT_DATABASE_URL') ?: '')));
    $env_driver = trim((string)(getenv('CBT_DB_DRIVER') ?: ''));
    $cfg_url = $plugin_cfg('cbt_db_url');
    $cfg_driver = $plugin_cfg('cbt_db_driver');
    $cfg_host = $plugin_cfg('cbt_db_host');
    $source = 'moodle_cfg';

    $dotenv = [];
    $base_dir = dirname(dirname(dirname(__DIR__)));
    $candidates = [];
    $cli_env_file = $cli_str('env-file');
    if ($cli_env_file !== '') {
        $candidates[] = $cli_env_file;
    }
    $explicit_env = trim((string)(getenv('CBT_ENV_PATH') ?: ''));
    if ($explicit_env !== '') {
        $candidates[] = $explicit_env;
    }
    $cfg_env = $plugin_cfg('nextjs_env_path');
    if ($cfg_env !== '') {
        $candidates[] = $cfg_env;
    }
    $candidates[] = $base_dir . '/aksaventra-dist/.env';
    $candidates[] = $base_dir . '/.aksaventra_rt/aksaventra-dist/.env';
    $candidates[] = dirname($base_dir) . '/aksaventra-cbt/.env';
    $candidates[] = 'D:/Project/Website/aksaventra-cbt/.env';

    foreach ($candidates as $cand) {
        if (is_file($cand) && is_readable($cand)) {
            $dotenv = parse_cbt_dotenv_file($cand);
            if (!empty($dotenv['DATABASE_URL']) || !empty($dotenv['DATABASE_PROVIDER'])) {
                $source = $cand;
                break;
            }
        }
    }

    $selected_url = '';
    $driver = '';

    if ($cli_url !== '') {
        $selected_url = $cli_url;
        $source = 'cli:--db-url';
    } else if ($cli_driver !== '' || $cli_str('db-host') !== '') {
        $driver = strtolower($cli_driver);
        $source = 'cli:flags';
    } else if ($env_url !== '') {
        $selected_url = $env_url;
        $source = 'env:CBT_DB_URL';
    } else if ($env_driver !== '' || trim((string)(getenv('CBT_DB_HOST') ?: '')) !== '') {
        $driver = strtolower($env_driver);
        $source = 'env:CBT_DB_*';
    } else if ($cfg_url !== '') {
        $selected_url = $cfg_url;
        $source = 'mod_cbt:cbt_db_url';
    } else if ($cfg_host !== '' || $cfg_driver !== '') {
        $driver = strtolower($cfg_driver);
        $source = 'mod_cbt:cbt_db_config';
    } else if (!empty($dotenv)) {
        $dot_provider = strtolower(trim((string)($dotenv['DATABASE_PROVIDER'] ?? '')));
        $dot_url = trim((string)($dotenv['DATABASE_URL'] ?? ''));
        $dot_pg = trim((string)($dotenv['DATABASE_URL_PG'] ?? ''));
        $dot_maria = trim((string)($dotenv['DATABASE_URL_MARIADB'] ?? ''));

        if (in_array($dot_provider, ['pgsql', 'postgres', 'postgresql'], true)) {
            $driver = 'postgresql';
            $selected_url = (strpos(strtolower($dot_url), 'postgres') === 0)
                ? $dot_url
                : ((strpos(strtolower($dot_pg), 'postgres') === 0) ? $dot_pg : $dot_url);
        } else if (in_array($dot_provider, ['mariadb', 'mysql'], true)) {
            $driver = 'mariadb';
            $selected_url = (strpos(strtolower($dot_url), 'mysql') === 0 || strpos(strtolower($dot_url), 'mariadb') === 0)
                ? $dot_url
                : (($dot_maria !== '') ? $dot_maria : $dot_url);
        } else if ($dot_url !== '') {
            $selected_url = $dot_url;
        }
    }

    $parsed_parts = ($selected_url !== '') ? parse_url($selected_url) : false;
    $url_query = [];
    if (is_array($parsed_parts) && !empty($parsed_parts['query'])) {
        parse_str((string)$parsed_parts['query'], $url_query);
    }

    if (is_array($parsed_parts) && !empty($parsed_parts['scheme'])) {
        $scheme = strtolower((string)$parsed_parts['scheme']);
        if (in_array($scheme, ['postgres', 'postgresql', 'pgsql'], true)) {
            $driver = 'postgresql';
        } else if (in_array($scheme, ['mysql', 'mariadb'], true)) {
            $driver = 'mariadb';
        }
    }

    if ($cli_driver !== '') {
        $driver = strtolower($cli_driver);
    } else if ($driver === '' && $env_driver !== '') {
        $driver = strtolower($env_driver);
    } else if ($driver === '' && $cfg_driver !== '') {
        $driver = strtolower($cfg_driver);
    }

    if ($driver === '') {
        $driver = !empty($cfg->dbtype) ? strtolower((string)$cfg->dbtype) : 'mariadb';
    }
    $is_pgsql = in_array($driver, ['pgsql', 'postgres', 'postgresql'], true);
    $default_port = $is_pgsql ? 5432 : 3306;

    $url_host = is_array($parsed_parts) && !empty($parsed_parts['host'])
        ? trim((string)$parsed_parts['host'], '[]')
        : '';
    $url_port = is_array($parsed_parts) && !empty($parsed_parts['port']) ? (int)$parsed_parts['port'] : 0;
    $url_user = is_array($parsed_parts) && isset($parsed_parts['user']) ? rawurldecode((string)$parsed_parts['user']) : '';
    $url_pass = is_array($parsed_parts) && isset($parsed_parts['pass']) ? rawurldecode((string)$parsed_parts['pass']) : null;
    $url_db = is_array($parsed_parts) && !empty($parsed_parts['path']) ? ltrim((string)$parsed_parts['path'], '/') : '';

    $url_sslmode = '';
    foreach (['sslmode', 'ssl-mode', 'ssl_mode', 'sslaccept', 'ssl'] as $qkey) {
        if (isset($url_query[$qkey]) && trim((string)$url_query[$qkey]) !== '') {
            $url_sslmode = trim((string)$url_query[$qkey]);
            break;
        }
    }
    $url_ssl_ca = '';
    foreach (['sslrootcert', 'sslca', 'ssl-ca', 'ssl_ca'] as $qkey) {
        if (isset($url_query[$qkey]) && trim((string)$url_query[$qkey]) !== '') {
            $url_ssl_ca = trim((string)$url_query[$qkey]);
            break;
        }
    }
    $url_schema = isset($url_query['schema']) ? trim((string)$url_query['schema']) : '';
    $url_timeout = isset($url_query['connect_timeout']) && is_numeric($url_query['connect_timeout'])
        ? (int)$url_query['connect_timeout']
        : 0;

    $env_host = trim((string)(getenv('CBT_DB_HOST') ?: ''));
    $env_port = trim((string)(getenv('CBT_DB_PORT') ?: ''));
    $env_user = trim((string)(getenv('CBT_DB_USER') ?: ''));
    $env_pass_raw = getenv('CBT_DB_PASS');
    $env_name = trim((string)(getenv('CBT_DB_NAME') ?: ''));
    $env_sslmode = trim((string)(getenv('CBT_DB_SSLMODE') ?: ''));
    $env_ssl_ca = trim((string)(getenv('CBT_DB_SSL_CA') ?: ''));
    $env_schema = trim((string)(getenv('CBT_DB_SCHEMA') ?: ''));
    $env_timeout = trim((string)(getenv('CBT_DB_TIMEOUT') ?: ''));

    $cfg_port = $plugin_cfg('cbt_db_port');
    $cfg_user = $plugin_cfg('cbt_db_user');
    $cfg_pass_val = function_exists('get_config') ? get_config('mod_cbt', 'cbt_db_pass') : false;
    $cfg_name = $plugin_cfg('cbt_db_name');
    $cfg_sslmode = $plugin_cfg('cbt_db_sslmode');
    $cfg_ssl_ca = $plugin_cfg('cbt_db_ssl_ca');
    $cfg_schema = $plugin_cfg('cbt_db_schema');
    $cfg_timeout = $plugin_cfg('cbt_db_timeout');

    $dbhost = $cli_str('db-host') !== ''
        ? $cli_str('db-host')
        : ($env_host !== ''
            ? $env_host
            : ($url_host !== ''
                ? $url_host
                : ($cfg_host !== ''
                    ? $cfg_host
                    : (!empty($cfg->dbhost) ? (string)$cfg->dbhost : '127.0.0.1'))));

    if ($cli_str('db-port') !== '' && is_numeric($cli_str('db-port'))) {
        $dbport = (int)$cli_str('db-port');
    } else if ($env_port !== '' && is_numeric($env_port)) {
        $dbport = (int)$env_port;
    } else if ($url_port > 0) {
        $dbport = $url_port;
    } else if ($cfg_port !== '' && is_numeric($cfg_port)) {
        $dbport = (int)$cfg_port;
    } else if (
        !is_cbt_remote_db_host($dbhost)
        && !empty($cfg->dboptions['dbport'])
        && strtolower((string)($cfg->dbtype ?? '')) === ($is_pgsql ? 'pgsql' : 'mariadb')
    ) {
        $dbport = (int)$cfg->dboptions['dbport'];
    } else {
        $dbport = $default_port;
    }

    $dbuser = $cli_str('db-user') !== ''
        ? $cli_str('db-user')
        : ($env_user !== ''
            ? $env_user
            : ($url_user !== ''
                ? $url_user
                : ($cfg_user !== ''
                    ? $cfg_user
                    : (!empty($cfg->dbuser) ? (string)$cfg->dbuser : ($is_pgsql ? 'postgres' : 'root')))));

    if ($cli_has('db-pass')) {
        $dbpass = (string)$cli_opts['db-pass'];
    } else if ($env_pass_raw !== false) {
        $dbpass = (string)$env_pass_raw;
    } else if ($url_pass !== null) {
        $dbpass = $url_pass;
    } else if ($cfg_pass_val !== false && $cfg_pass_val !== null && $cfg_pass_val !== '') {
        $dbpass = (string)$cfg_pass_val;
    } else {
        $dbpass = isset($cfg->dbpass) ? (string)$cfg->dbpass : '';
    }

    $cbt_dbname = $cli_str('db-name') !== ''
        ? $cli_str('db-name')
        : ($env_name !== ''
            ? $env_name
            : ($url_db !== ''
                ? $url_db
                : ($cfg_name !== '' ? $cfg_name : 'aksaventra_cbt')));

    $sslmode = $cli_str('db-sslmode') !== ''
        ? $cli_str('db-sslmode')
        : ($env_sslmode !== ''
            ? $env_sslmode
            : ($url_sslmode !== '' ? $url_sslmode : $cfg_sslmode));

    $ssl_ca = $cli_str('db-ssl-ca') !== ''
        ? $cli_str('db-ssl-ca')
        : ($env_ssl_ca !== ''
            ? $env_ssl_ca
            : ($url_ssl_ca !== '' ? $url_ssl_ca : $cfg_ssl_ca));

    $schema = $cli_str('db-schema') !== ''
        ? $cli_str('db-schema')
        : ($env_schema !== ''
            ? $env_schema
            : ($url_schema !== '' ? $url_schema : ($cfg_schema !== '' ? $cfg_schema : 'public')));

    $timeout = 15;
    if ($cli_str('db-timeout') !== '' && is_numeric($cli_str('db-timeout'))) {
        $timeout = max(3, (int)$cli_str('db-timeout'));
    } else if ($env_timeout !== '' && is_numeric($env_timeout)) {
        $timeout = max(3, (int)$env_timeout);
    } else if ($url_timeout > 0) {
        $timeout = max(3, $url_timeout);
    } else if ($cfg_timeout !== '' && is_numeric($cfg_timeout)) {
        $timeout = max(3, (int)$cfg_timeout);
    }

    $env_skip_create = strtolower(trim((string)(getenv('CBT_DB_SKIP_CREATE') ?: '')));
    $skip_create_db = !empty($cli_opts['skip-create-db'])
        || in_array($env_skip_create, ['1', 'true', 'yes'], true);

    return [
        'driver' => $is_pgsql ? 'postgresql' : 'mariadb',
        'is_pgsql' => $is_pgsql,
        'host' => $dbhost,
        'port' => $dbport,
        'user' => $dbuser,
        'pass' => $dbpass,
        'dbname' => $cbt_dbname,
        'schema' => $schema,
        'sslmode' => $sslmode,
        'ssl_ca' => $ssl_ca,
        'timeout' => $timeout,
        'skip_create_db' => $skip_create_db,
        'is_remote' => is_cbt_remote_db_host($dbhost),
        'source' => $source,
    ];
}
}

$log_progress = static function (string $msg): void {
    fwrite(STDERR, '[' . date('H:i:s') . '] ' . $msg . "\n");
};

try {
    $db_target = resolve_cbt_db_target($CFG, $cli_db_options);
    $is_pgsql = $db_target['is_pgsql'];
    $dbhost = $db_target['host'];
    $dbport = $db_target['port'];
    $dbuser = $db_target['user'];
    $dbpass = $db_target['pass'];
    $cbt_dbname = $db_target['dbname'];
    $db_schema = $db_target['schema'];
    $sslmode = $db_target['sslmode'];
    $ssl_ca = $db_target['ssl_ca'];
    $db_timeout = $db_target['timeout'];
    $skip_create_db = $db_target['skip_create_db'];

    $log_progress("Menghubungkan ke {$db_target['driver']} ({$dbhost}:{$dbport}/{$cbt_dbname})...");

    $pdo_opts = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => $db_timeout,
    ];

    if ($is_pgsql) {
        if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('Ekstensi PHP pdo_pgsql belum aktif, diperlukan untuk sinkronisasi ke PostgreSQL.');
        }

        $build_pg_dsn = static function (string $target_db) use ($dbhost, $dbport, $db_timeout, $sslmode, $ssl_ca): string {
            $dsn_parts = [
                "host={$dbhost}",
                "port={$dbport}",
                "dbname={$target_db}",
                "connect_timeout={$db_timeout}",
            ];
            if ($sslmode !== '') {
                $norm_ssl = strtolower($sslmode);
                if (in_array($norm_ssl, ['true', '1', 'required'], true)) {
                    $norm_ssl = 'require';
                } else if (in_array($norm_ssl, ['false', '0'], true)) {
                    $norm_ssl = 'disable';
                }
                $dsn_parts[] = "sslmode={$norm_ssl}";
            }
            if ($ssl_ca !== '') {
                $dsn_parts[] = "sslrootcert={$ssl_ca}";
            }
            return 'pgsql:' . implode(';', $dsn_parts);
        };

        if (!$skip_create_db) {
            try {
                $pdo_server = new PDO($build_pg_dsn('postgres'), $dbuser, $dbpass, $pdo_opts);
                $stmt_check_db = $pdo_server->prepare("SELECT 1 FROM pg_database WHERE datname = ?");
                $stmt_check_db->execute([$cbt_dbname]);
                if (!$stmt_check_db->fetch()) {
                    $safe_dbname = str_replace('"', '""', $cbt_dbname);
                    $pdo_server->exec("CREATE DATABASE \"{$safe_dbname}\" ENCODING 'UTF8'");
                }
            } catch (Throwable $pgCreateErr) {
                // Proceed directly to target DB
            }
        }

        $pdo = new PDO($build_pg_dsn($cbt_dbname), $dbuser, $dbpass, $pdo_opts);

        // Optimasi performa bulk write sesi ini tanpa mengubah config global PostgreSQL
        $pdo->exec("SET synchronous_commit = off");

        if ($db_schema !== '' && strtolower($db_schema) !== 'public') {
            $safe_schema = str_replace('"', '""', $db_schema);
            try {
                $pdo->exec("CREATE SCHEMA IF NOT EXISTS \"{$safe_schema}\"");
            } catch (Throwable $schemaErr) {
                // Proceed if schema exists
            }
            $pdo->exec("SET search_path TO \"{$safe_schema}\", public");
        }

        // Ensure PostgreSQL enums and Prisma tables exist
        $pdo->exec("
            DO \$\$ BEGIN
                CREATE TYPE \"UserRole\" AS ENUM ('ADMIN', 'TEACHER', 'PROCTOR', 'STUDENT');
            EXCEPTION
                WHEN duplicate_object THEN null;
            END \$\$;
        ");
        $pdo->exec("
            DO \$\$ BEGIN
                CREATE TYPE \"AttemptStatus\" AS ENUM ('IN_PROGRESS', 'LOCKED', 'SUBMITTED', 'ABANDONED');
            EXCEPTION
                WHEN duplicate_object THEN null;
            END \$\$;
        ");
        $pdo->exec("
            DO \$\$ BEGIN
                CREATE TYPE \"ViolationEventType\" AS ENUM ('TAB_BLUR', 'FULLSCREEN_EXIT', 'DEVTOOLS_OPEN', 'AI_USAGE_DETECTED', 'UNSUPPORTED_BROWSER', 'PROCTOR_UNLOCK', 'PROCTOR_RESET_DEVICE', 'TIME_EXTEND', 'FORCE_SUBMIT');
            EXCEPTION
                WHEN duplicate_object THEN null;
            END \$\$;
        ");
        try {
            $pdo->exec("ALTER TYPE \"ViolationEventType\" ADD VALUE IF NOT EXISTS 'AI_USAGE_DETECTED';");
            $pdo->exec("ALTER TYPE \"ViolationEventType\" ADD VALUE IF NOT EXISTS 'UNSUPPORTED_BROWSER';");
        } catch (Throwable $enumErr) {
            // Ignore on older PG servers
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS \"CourseCategory\" (
                \"id\" VARCHAR(191) NOT NULL PRIMARY KEY,
                \"moodleCategoryId\" INTEGER NULL UNIQUE,
                \"name\" VARCHAR(191) NOT NULL,
                \"idNumber\" VARCHAR(191) NULL,
                \"parentId\" VARCHAR(191) NULL,
                \"depth\" INTEGER NOT NULL DEFAULT 1,
                \"isVisible\" BOOLEAN NOT NULL DEFAULT TRUE,
                \"sortOrder\" INTEGER NOT NULL DEFAULT 0,
                \"createdAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                \"updatedAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                CONSTRAINT \"CourseCategory_parentId_fkey\" FOREIGN KEY (\"parentId\") REFERENCES \"CourseCategory\" (\"id\") ON DELETE SET NULL ON UPDATE CASCADE
            );
            CREATE INDEX IF NOT EXISTS \"CourseCategory_parentId_isVisible_idx\" ON \"CourseCategory\" (\"parentId\", \"isVisible\");
            CREATE INDEX IF NOT EXISTS \"CourseCategory_name_idx\" ON \"CourseCategory\" (\"name\");
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS \"Subject\" (
                \"id\" VARCHAR(191) NOT NULL PRIMARY KEY,
                \"moodleCourseId\" INTEGER NULL UNIQUE,
                \"courseIdNumber\" VARCHAR(191) NULL,
                \"name\" VARCHAR(191) NOT NULL UNIQUE,
                \"shortName\" VARCHAR(191) NULL,
                \"description\" VARCHAR(191) NULL,
                \"isVisible\" BOOLEAN NOT NULL DEFAULT TRUE,
                \"categoryId\" VARCHAR(191) NULL,
                \"createdAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                \"updatedAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                CONSTRAINT \"Subject_categoryId_fkey\" FOREIGN KEY (\"categoryId\") REFERENCES \"CourseCategory\" (\"id\") ON DELETE SET NULL ON UPDATE CASCADE
            );
        ");
        $pdo->exec("ALTER TABLE \"Subject\" ADD COLUMN IF NOT EXISTS \"isVisible\" BOOLEAN NOT NULL DEFAULT TRUE;");
        $pdo->exec("ALTER TABLE \"Subject\" ADD COLUMN IF NOT EXISTS \"courseIdNumber\" VARCHAR(191) NULL;");
        $pdo->exec("ALTER TABLE \"Subject\" ADD COLUMN IF NOT EXISTS \"categoryId\" VARCHAR(191) NULL;");
        $pdo->exec("CREATE INDEX IF NOT EXISTS \"Subject_categoryId_isVisible_idx\" ON \"Subject\" (\"categoryId\", \"isVisible\");");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS \"SubjectTeacher\" (
                \"id\" VARCHAR(191) NOT NULL PRIMARY KEY,
                \"subjectId\" VARCHAR(191) NOT NULL,
                \"userId\" VARCHAR(191) NOT NULL,
                \"createdAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                CONSTRAINT \"SubjectTeacher_subjectId_userId_key\" UNIQUE (\"subjectId\", \"userId\"),
                CONSTRAINT \"SubjectTeacher_subjectId_fkey\" FOREIGN KEY (\"subjectId\") REFERENCES \"Subject\" (\"id\") ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT \"SubjectTeacher_userId_fkey\" FOREIGN KEY (\"userId\") REFERENCES \"User\" (\"id\") ON DELETE CASCADE ON UPDATE CASCADE
            );
            CREATE INDEX IF NOT EXISTS \"SubjectTeacher_userId_idx\" ON \"SubjectTeacher\" (\"userId\");
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS \"Question\" (
                \"id\" VARCHAR(191) NOT NULL PRIMARY KEY,
                \"moodleQuestionId\" INTEGER NULL UNIQUE,
                \"code\" VARCHAR(191) NOT NULL UNIQUE,
                \"subject\" VARCHAR(191) NOT NULL,
                \"gradeLevel\" VARCHAR(191) NOT NULL,
                \"type\" VARCHAR(191) NOT NULL,
                \"stem\" TEXT NOT NULL,
                \"imageUrl\" VARCHAR(191) NULL,
                \"points\" DOUBLE PRECISION NOT NULL DEFAULT 1,
                \"tolerance\" DOUBLE PRECISION NULL,
                \"optionsJson\" JSONB NOT NULL,
                \"explanation\" TEXT NULL,
                \"createdAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                \"updatedAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
            );
            CREATE INDEX IF NOT EXISTS \"Question_subject_gradeLevel_idx\" ON \"Question\" (\"subject\", \"gradeLevel\");
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS \"ClassGroup\" (
                \"id\" VARCHAR(191) NOT NULL PRIMARY KEY,
                \"moodleId\" INTEGER NULL UNIQUE,
                \"name\" VARCHAR(191) NOT NULL UNIQUE,
                \"code\" VARCHAR(191) NULL,
                \"description\" TEXT NULL,
                \"createdAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                \"updatedAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
            );
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS \"User\" (
                \"id\" VARCHAR(191) NOT NULL PRIMARY KEY,
                \"moodleUserId\" INTEGER NULL UNIQUE,
                \"username\" VARCHAR(191) NOT NULL UNIQUE,
                \"fullName\" VARCHAR(191) NOT NULL,
                \"passwordHash\" VARCHAR(191) NOT NULL,
                \"role\" \"UserRole\" NOT NULL DEFAULT 'STUDENT',
                \"className\" VARCHAR(191) NULL,
                \"classGroupId\" VARCHAR(191) NULL,
                \"roomCode\" VARCHAR(191) NULL,
                \"isActive\" BOOLEAN NOT NULL DEFAULT TRUE,
                \"createdAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                \"updatedAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                CONSTRAINT \"User_classGroupId_fkey\" FOREIGN KEY (\"classGroupId\") REFERENCES \"ClassGroup\" (\"id\") ON DELETE SET NULL ON UPDATE CASCADE
            );
            CREATE INDEX IF NOT EXISTS \"User_role_roomCode_idx\" ON \"User\" (\"role\", \"roomCode\");
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS \"Exam\" (
                \"id\" VARCHAR(191) NOT NULL PRIMARY KEY,
                \"moodleCbtId\" INTEGER NOT NULL UNIQUE,
                \"title\" VARCHAR(191) NOT NULL,
                \"courseName\" VARCHAR(191) NOT NULL,
                \"durationSeconds\" INTEGER NOT NULL DEFAULT 7200,
                \"maxStrikes\" INTEGER NOT NULL DEFAULT 3,
                \"sebRequired\" BOOLEAN NOT NULL DEFAULT FALSE,
                \"sebConfigKey\" VARCHAR(191) NULL,
                \"activeToken\" VARCHAR(10) NOT NULL,
                \"tokenExpiresAt\" TIMESTAMP(3) NOT NULL,
                \"snapshotHash\" VARCHAR(191) NULL,
                \"questionsJson\" JSONB NOT NULL,
                \"answerKeysJson\" JSONB NOT NULL,
                \"timeOpen\" TIMESTAMP(3) NOT NULL,
                \"timeClose\" TIMESTAMP(3) NOT NULL,
                \"createdAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                \"updatedAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3)
            );
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS \"Attempt\" (
                \"id\" VARCHAR(191) NOT NULL PRIMARY KEY,
                \"moodleAttemptId\" INTEGER NULL UNIQUE,
                \"examId\" VARCHAR(191) NOT NULL,
                \"userId\" VARCHAR(191) NOT NULL,
                \"status\" \"AttemptStatus\" NOT NULL DEFAULT 'IN_PROGRESS',
                \"startedAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                \"finishedAt\" TIMESTAMP(3) NULL,
                \"extraTimeSeconds\" INTEGER NOT NULL DEFAULT 0,
                \"strikeCount\" INTEGER NOT NULL DEFAULT 0,
                \"deviceHash\" VARCHAR(128) NOT NULL,
                \"ipAddress\" VARCHAR(45) NOT NULL,
                \"questionOrder\" JSONB NOT NULL,
                \"answersJson\" JSONB NOT NULL,
                \"syncVersion\" INTEGER NOT NULL DEFAULT 0,
                \"finalScore\" DOUBLE PRECISION NULL,
                \"syncedToMoodle\" BOOLEAN NOT NULL DEFAULT FALSE,
                \"lastHeartbeatAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                \"createdAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                \"updatedAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                CONSTRAINT \"Attempt_examId_userId_key\" UNIQUE (\"examId\", \"userId\"),
                CONSTRAINT \"Attempt_examId_fkey\" FOREIGN KEY (\"examId\") REFERENCES \"Exam\" (\"id\") ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT \"Attempt_userId_fkey\" FOREIGN KEY (\"userId\") REFERENCES \"User\" (\"id\") ON DELETE CASCADE ON UPDATE CASCADE
            );
            CREATE INDEX IF NOT EXISTS \"Attempt_examId_status_idx\" ON \"Attempt\" (\"examId\", \"status\");
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS \"ViolationLog\" (
                \"id\" VARCHAR(191) NOT NULL PRIMARY KEY,
                \"attemptId\" VARCHAR(191) NOT NULL,
                \"eventType\" \"ViolationEventType\" NOT NULL,
                \"details\" JSONB NULL,
                \"createdAt\" TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                CONSTRAINT \"ViolationLog_attemptId_fkey\" FOREIGN KEY (\"attemptId\") REFERENCES \"Attempt\" (\"id\") ON DELETE CASCADE ON UPDATE CASCADE
            );
            CREATE INDEX IF NOT EXISTS \"ViolationLog_attemptId_createdAt_idx\" ON \"ViolationLog\" (\"attemptId\", \"createdAt\");
        ");
    } else {
        if (!in_array('mysql', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('Ekstensi PHP pdo_mysql belum aktif, diperlukan untuk sinkronisasi ke MariaDB/MySQL.');
        }

        $sslmode_norm = strtolower(trim($sslmode));
        if ($ssl_ca !== '' && defined('PDO::MYSQL_ATTR_SSL_CA')) {
            $pdo_opts[PDO::MYSQL_ATTR_SSL_CA] = $ssl_ca;
        }
        if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
            if (in_array($sslmode_norm, ['verify-ca', 'verify_ca', 'verify-full', 'verify_identity', 'strict'], true)) {
                $pdo_opts[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            } else if (in_array($sslmode_norm, ['require', 'required', 'prefer', 'preferred', 'true', '1', 'on'], true)) {
                $pdo_opts[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = false;
            }
        }

        if (!$skip_create_db) {
            try {
                $dsn_server = "mysql:host={$dbhost};port={$dbport};charset=utf8mb4";
                $pdo_server = new PDO($dsn_server, $dbuser, $dbpass, $pdo_opts);

                $safe_dbname = str_replace('`', '``', $cbt_dbname);
                $pdo_server->exec("CREATE DATABASE IF NOT EXISTS `{$safe_dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            } catch (Throwable $mysqlCreateErr) {
                // Proceed directly to target DB
            }
        }

        $dsn_cbt = "mysql:host={$dbhost};port={$dbport};dbname={$cbt_dbname};charset=utf8mb4";
        $pdo = new PDO($dsn_cbt, $dbuser, $dbpass, $pdo_opts);

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `CourseCategory` (
                `id` VARCHAR(191) NOT NULL PRIMARY KEY,
                `moodleCategoryId` INT NULL UNIQUE,
                `name` VARCHAR(191) NOT NULL,
                `idNumber` VARCHAR(191) NULL,
                `parentId` VARCHAR(191) NULL,
                `depth` INT NOT NULL DEFAULT 1,
                `isVisible` TINYINT(1) NOT NULL DEFAULT 1,
                `sortOrder` INT NOT NULL DEFAULT 0,
                `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                `updatedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
                INDEX `CourseCategory_parentId_isVisible_idx` (`parentId`, `isVisible`),
                INDEX `CourseCategory_name_idx` (`name`),
                CONSTRAINT `CourseCategory_parentId_fkey` FOREIGN KEY (`parentId`) REFERENCES `CourseCategory` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `Subject` (
                `id` VARCHAR(191) NOT NULL PRIMARY KEY,
                `moodleCourseId` INT NULL UNIQUE,
                `courseIdNumber` VARCHAR(191) NULL,
                `name` VARCHAR(191) NOT NULL UNIQUE,
                `shortName` VARCHAR(191) NULL,
                `description` VARCHAR(191) NULL,
                `isVisible` TINYINT(1) NOT NULL DEFAULT 1,
                `categoryId` VARCHAR(191) NULL,
                `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                `updatedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
                INDEX `Subject_categoryId_isVisible_idx` (`categoryId`, `isVisible`),
                CONSTRAINT `Subject_categoryId_fkey` FOREIGN KEY (`categoryId`) REFERENCES `CourseCategory` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
        $stmt_has_is_visible = $pdo->query("SHOW COLUMNS FROM `Subject` LIKE 'isVisible'");
        if (!$stmt_has_is_visible->fetch()) {
            $pdo->exec("ALTER TABLE `Subject` ADD COLUMN `isVisible` TINYINT(1) NOT NULL DEFAULT 1 AFTER `description`");
        }
        $stmt_has_cidnum = $pdo->query("SHOW COLUMNS FROM `Subject` LIKE 'courseIdNumber'");
        if (!$stmt_has_cidnum->fetch()) {
            $pdo->exec("ALTER TABLE `Subject` ADD COLUMN `courseIdNumber` VARCHAR(191) NULL AFTER `moodleCourseId`");
        }
        $stmt_has_catid = $pdo->query("SHOW COLUMNS FROM `Subject` LIKE 'categoryId'");
        if (!$stmt_has_catid->fetch()) {
            $pdo->exec("ALTER TABLE `Subject` ADD COLUMN `categoryId` VARCHAR(191) NULL AFTER `isVisible`");
        }

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `SubjectTeacher` (
                `id` VARCHAR(191) NOT NULL PRIMARY KEY,
                `subjectId` VARCHAR(191) NOT NULL,
                `userId` VARCHAR(191) NOT NULL,
                `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                UNIQUE INDEX `SubjectTeacher_subjectId_userId_key` (`subjectId`, `userId`),
                INDEX `SubjectTeacher_userId_idx` (`userId`),
                CONSTRAINT `SubjectTeacher_subjectId_fkey` FOREIGN KEY (`subjectId`) REFERENCES `Subject` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `SubjectTeacher_userId_fkey` FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `Question` (
                `id` VARCHAR(191) NOT NULL PRIMARY KEY,
                `moodleQuestionId` INT NULL UNIQUE,
                `code` VARCHAR(191) NOT NULL UNIQUE,
                `subject` VARCHAR(191) NOT NULL,
                `gradeLevel` VARCHAR(191) NOT NULL,
                `type` VARCHAR(191) NOT NULL,
                `stem` TEXT NOT NULL,
                `imageUrl` VARCHAR(191) NULL,
                `points` DOUBLE NOT NULL DEFAULT 1,
                `tolerance` DOUBLE NULL,
                `optionsJson` JSON NOT NULL,
                `explanation` TEXT NULL,
                `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                `updatedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
                INDEX `Question_subject_gradeLevel_idx` (`subject`, `gradeLevel`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ClassGroup` (
                `id` VARCHAR(191) NOT NULL PRIMARY KEY,
                `moodleId` INT NULL UNIQUE,
                `name` VARCHAR(191) NOT NULL UNIQUE,
                `code` VARCHAR(191) NULL,
                `description` TEXT NULL,
                `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                `updatedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `User` (
                `id` VARCHAR(191) NOT NULL PRIMARY KEY,
                `moodleUserId` INT NULL UNIQUE,
                `username` VARCHAR(191) NOT NULL UNIQUE,
                `fullName` VARCHAR(191) NOT NULL,
                `passwordHash` VARCHAR(191) NOT NULL,
                `role` ENUM('ADMIN', 'TEACHER', 'PROCTOR', 'STUDENT') NOT NULL DEFAULT 'STUDENT',
                `className` VARCHAR(191) NULL,
                `classGroupId` VARCHAR(191) NULL,
                `roomCode` VARCHAR(191) NULL,
                `isActive` TINYINT(1) NOT NULL DEFAULT 1,
                `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                `updatedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
                INDEX `User_role_roomCode_idx` (`role`, `roomCode`),
                CONSTRAINT `User_classGroupId_fkey` FOREIGN KEY (`classGroupId`) REFERENCES `ClassGroup` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `Exam` (
                `id` VARCHAR(191) NOT NULL PRIMARY KEY,
                `moodleCbtId` INT NOT NULL UNIQUE,
                `title` VARCHAR(191) NOT NULL,
                `courseName` VARCHAR(191) NOT NULL,
                `durationSeconds` INT NOT NULL DEFAULT 7200,
                `maxStrikes` INT NOT NULL DEFAULT 3,
                `sebRequired` TINYINT(1) NOT NULL DEFAULT 0,
                `sebConfigKey` VARCHAR(191) NULL,
                `activeToken` VARCHAR(10) NOT NULL,
                `tokenExpiresAt` DATETIME(3) NOT NULL,
                `snapshotHash` VARCHAR(191) NULL,
                `questionsJson` JSON NOT NULL,
                `answerKeysJson` JSON NOT NULL,
                `timeOpen` DATETIME(3) NOT NULL,
                `timeClose` DATETIME(3) NOT NULL,
                `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                `updatedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `Attempt` (
                `id` VARCHAR(191) NOT NULL PRIMARY KEY,
                `moodleAttemptId` INT NULL UNIQUE,
                `examId` VARCHAR(191) NOT NULL,
                `userId` VARCHAR(191) NOT NULL,
                `status` ENUM('IN_PROGRESS', 'LOCKED', 'SUBMITTED', 'ABANDONED') NOT NULL DEFAULT 'IN_PROGRESS',
                `startedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                `finishedAt` DATETIME(3) NULL,
                `extraTimeSeconds` INT NOT NULL DEFAULT 0,
                `strikeCount` INT NOT NULL DEFAULT 0,
                `deviceHash` VARCHAR(128) NOT NULL,
                `ipAddress` VARCHAR(45) NOT NULL,
                `questionOrder` JSON NOT NULL,
                `answersJson` JSON NOT NULL,
                `syncVersion` INT NOT NULL DEFAULT 0,
                `finalScore` DOUBLE NULL,
                `syncedToMoodle` TINYINT(1) NOT NULL DEFAULT 0,
                `lastHeartbeatAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                `updatedAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
                UNIQUE KEY `Attempt_examId_userId_key` (`examId`, `userId`),
                INDEX `Attempt_examId_status_idx` (`examId`, `status`),
                CONSTRAINT `Attempt_examId_fkey` FOREIGN KEY (`examId`) REFERENCES `Exam` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `Attempt_userId_fkey` FOREIGN KEY (`userId`) REFERENCES `User` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `ViolationLog` (
                `id` VARCHAR(191) NOT NULL PRIMARY KEY,
                `attemptId` VARCHAR(191) NOT NULL,
                `eventType` ENUM('TAB_BLUR', 'FULLSCREEN_EXIT', 'DEVTOOLS_OPEN', 'AI_USAGE_DETECTED', 'UNSUPPORTED_BROWSER', 'PROCTOR_UNLOCK', 'PROCTOR_RESET_DEVICE', 'TIME_EXTEND', 'FORCE_SUBMIT') NOT NULL,
                `details` JSON NULL,
                `createdAt` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
                INDEX `ViolationLog_attemptId_createdAt_idx` (`attemptId`, `createdAt`),
                CONSTRAINT `ViolationLog_attemptId_fkey` FOREIGN KEY (`attemptId`) REFERENCES `Attempt` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
        try {
            $stmt_vlog_col = $pdo->query("SHOW COLUMNS FROM `ViolationLog` LIKE 'eventType'");
            $vlog_col = $stmt_vlog_col ? $stmt_vlog_col->fetch() : false;
            $col_type = is_array($vlog_col) ? (string)($vlog_col['Type'] ?? '') : '';
            if ($col_type !== '' && (strpos($col_type, 'AI_USAGE_DETECTED') === false || strpos($col_type, 'UNSUPPORTED_BROWSER') === false)) {
                $pdo->exec("ALTER TABLE `ViolationLog` MODIFY COLUMN `eventType` ENUM('TAB_BLUR', 'FULLSCREEN_EXIT', 'DEVTOOLS_OPEN', 'AI_USAGE_DETECTED', 'UNSUPPORTED_BROWSER', 'PROCTOR_UNLOCK', 'PROCTOR_RESET_DEVICE', 'TIME_EXTEND', 'FORCE_SUBMIT') NOT NULL");
            }
        } catch (Throwable $enumAlterErr) {
            // Non-fatal
        }
    }

    // Cross-database SQL prepare helper (converts MySQL backticks and NOW(3) for PostgreSQL)
    $prepare_sql = function (string $sql) use ($pdo, $is_pgsql): PDOStatement {
        if ($is_pgsql) {
            $sql = str_replace(['`', 'NOW(3)'], ['"', 'CURRENT_TIMESTAMP(3)'], $sql);
        }
        return $pdo->prepare($sql);
    };

    // Cross-database boolean binding helper
    $to_db_bool = function (bool $val) use ($is_pgsql) {
        return $is_pgsql ? ($val ? 'true' : 'false') : ($val ? 1 : 0);
    };

    // Inisialisasi Moodle DB Manager sebelum tahap 0a
    $dbman = $DB->get_manager();

    // 0a. SINKRONISASI KATEGORI & SUBKATEGORI COURSE (MDL_COURSE_CATEGORIES -> CourseCategory)
    $log_progress("Tahap 0a: Menyinkronkan CourseCategory...");
    $category_uuid_by_moodle_id = [];
    $category_count = 0;
    if ($dbman->table_exists('course_categories')) {
        $moodle_cats = $DB->get_records(
            'course_categories',
            null,
            'depth ASC, sortorder ASC, id ASC',
            'id, name, idnumber, parent, depth, visible, sortorder'
        );
        $stmt_cat_select = $prepare_sql("SELECT `id` FROM `CourseCategory` WHERE `moodleCategoryId` = ? LIMIT 1");
        $stmt_cat_select_name_root = $prepare_sql("SELECT `id` FROM `CourseCategory` WHERE `name` = ? AND `parentId` IS NULL LIMIT 1");
        $stmt_cat_select_name_child = $prepare_sql("SELECT `id` FROM `CourseCategory` WHERE `name` = ? AND `parentId` = ? LIMIT 1");
        $stmt_cat_update = $prepare_sql("UPDATE `CourseCategory` SET `moodleCategoryId` = ?, `name` = ?, `idNumber` = ?, `parentId` = ?, `depth` = ?, `isVisible` = ?, `sortOrder` = ?, `updatedAt` = NOW(3) WHERE `id` = ?");
        $stmt_cat_insert = $prepare_sql("INSERT INTO `CourseCategory` (`id`, `moodleCategoryId`, `name`, `idNumber`, `parentId`, `depth`, `isVisible`, `sortOrder`, `createdAt`, `updatedAt`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))");

        $pdo->beginTransaction();
        foreach ($moodle_cats as $cat) {
            $cat_moodle_id = (int)$cat->id;
            $cat_name = mb_substr(trim((string)$cat->name), 0, 190);
            if ($cat_name === '') {
                continue;
            }
            $cat_idnum = mb_substr(trim((string)($cat->idnumber ?? '')), 0, 190) ?: null;
            $parent_moodle = (int)($cat->parent ?? 0);
            $parent_uuid = ($parent_moodle > 0 && isset($category_uuid_by_moodle_id[$parent_moodle]))
                ? $category_uuid_by_moodle_id[$parent_moodle]
                : null;
            $cat_depth = max(1, (int)($cat->depth ?? 1));
            $cat_vis = $to_db_bool((int)($cat->visible ?? 1) === 1);
            $cat_sort = (int)($cat->sortorder ?? 0);

            $stmt_cat_select->execute([$cat_moodle_id]);
            $crow = $stmt_cat_select->fetch();
            if (!$crow) {
                if ($parent_uuid === null) {
                    $stmt_cat_select_name_root->execute([$cat_name]);
                    $crow = $stmt_cat_select_name_root->fetch();
                } else {
                    $stmt_cat_select_name_child->execute([$cat_name, $parent_uuid]);
                    $crow = $stmt_cat_select_name_child->fetch();
                }
            }

            if ($crow) {
                $cat_uuid = $crow['id'];
                $stmt_cat_update->execute([$cat_moodle_id, $cat_name, $cat_idnum, $parent_uuid, $cat_depth, $cat_vis, $cat_sort, $cat_uuid]);
            } else {
                $cat_uuid = generate_uuid_v4();
                $stmt_cat_insert->execute([$cat_uuid, $cat_moodle_id, $cat_name, $cat_idnum, $parent_uuid, $cat_depth, $cat_vis, $cat_sort]);
            }
            $category_uuid_by_moodle_id[$cat_moodle_id] = $cat_uuid;
            $category_count++;
        }
        $pdo->commit();
    }
    $log_progress("  -> CourseCategory selesai: {$category_count}");

    // 0b. SINKRONISASI MATA PELAJARAN (COURSE -> Subject)
    $log_progress("Tahap 0b: Menyinkronkan Subject (Courses)...");
    $courses = $DB->get_records_select('course', 'id > 1', null, 'fullname ASC', 'id, category, fullname, shortname, idnumber, summary, visible');
    $course_count = 0;
    $course_subject_name_map = [];
    $stmt_sub_select_mid = $prepare_sql("SELECT `id` FROM `Subject` WHERE `moodleCourseId` = ? LIMIT 1");
    $stmt_sub_select_unlinked = $prepare_sql("SELECT `id` FROM `Subject` WHERE `name` = ? AND `moodleCourseId` IS NULL LIMIT 1");
    $stmt_sub_name_check = $prepare_sql("SELECT `id` FROM `Subject` WHERE `name` = ? AND `id` <> ? LIMIT 1");
    $stmt_sub_name_any = $prepare_sql("SELECT `id` FROM `Subject` WHERE `name` = ? LIMIT 1");
    $stmt_sub_update = $prepare_sql("UPDATE `Subject` SET `moodleCourseId` = ?, `courseIdNumber` = ?, `name` = ?, `shortName` = ?, `description` = ?, `isVisible` = ?, `categoryId` = ?, `updatedAt` = NOW(3) WHERE `id` = ?");
    $stmt_sub_insert = $prepare_sql("INSERT INTO `Subject` (`id`, `moodleCourseId`, `courseIdNumber`, `name`, `shortName`, `description`, `isVisible`, `categoryId`, `createdAt`, `updatedAt`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))");

    $pdo->beginTransaction();
    foreach ($courses as $course) {
        $cid = (int)$course->id;
        $cname = mb_substr(trim((string)$course->fullname), 0, 190);
        if ($cname === '') {
            continue;
        }
        $cshort = mb_substr(trim((string)($course->shortname ?? '')), 0, 190) ?: null;
        $cidnum = mb_substr(trim((string)($course->idnumber ?? '')), 0, 190) ?: null;
        $cdesc = mb_substr(trim(strip_tags((string)($course->summary ?? ''))), 0, 190) ?: null;
        $cvis = $to_db_bool((int)($course->visible ?? 1) === 1);
        $moodle_cat_id = (int)($course->category ?? 0);
        $cat_uuid = ($moodle_cat_id > 0 && isset($category_uuid_by_moodle_id[$moodle_cat_id]))
            ? $category_uuid_by_moodle_id[$moodle_cat_id]
            : null;

        $stmt_sub_select_mid->execute([$cid]);
        $srow = $stmt_sub_select_mid->fetch();

        if (!$srow) {
            $stmt_sub_select_unlinked->execute([$cname]);
            $srow = $stmt_sub_select_unlinked->fetch();
        }

        if ($srow) {
            $stmt_sub_name_check->execute([$cname, $srow['id']]);
            if ($stmt_sub_name_check->fetch()) {
                $suffix = $cshort ? " ({$cshort})" : " (#{$cid})";
                $cname = mb_substr($cname, 0, 190 - mb_strlen($suffix)) . $suffix;
                $stmt_sub_name_check->execute([$cname, $srow['id']]);
                if ($stmt_sub_name_check->fetch()) {
                    $suffix = " (#{$cid})";
                    $cname = mb_substr($cname, 0, 190 - mb_strlen($suffix)) . $suffix;
                }
            }
            $stmt_sub_update->execute([$cid, $cidnum, $cname, $cshort, $cdesc, $cvis, $cat_uuid, $srow['id']]);
        } else {
            $stmt_sub_name_any->execute([$cname]);
            if ($stmt_sub_name_any->fetch()) {
                $suffix = $cshort ? " ({$cshort})" : " (#{$cid})";
                $cname = mb_substr($cname, 0, 190 - mb_strlen($suffix)) . $suffix;
                $stmt_sub_name_any->execute([$cname]);
                if ($stmt_sub_name_any->fetch()) {
                    $suffix = " (#{$cid})";
                    $cname = mb_substr($cname, 0, 190 - mb_strlen($suffix)) . $suffix;
                }
            }
            $stmt_sub_insert->execute([generate_uuid_v4(), $cid, $cidnum, $cname, $cshort, $cdesc, $cvis, $cat_uuid]);
        }
        $course_subject_name_map[$cid] = $cname;
        $course_count++;

        if ($course_count % 250 === 0) {
            $pdo->commit();
            $pdo->beginTransaction();
            $log_progress("  -> Subject diproses: {$course_count}...");
        }
    }
    if ($pdo->inTransaction()) {
        $pdo->commit();
    }
    $log_progress("  -> Subject selesai: {$course_count}");

    // 1. SINKRONISASI KELAS (COHORT) - konsolidasi cohort per-siswa seperti 7A_001 -> 7A
    $log_progress("Tahap 1: Menyinkronkan ClassGroup (Cohorts)...");
    $cohorts = $DB->get_records('cohort', null, 'name ASC', 'id, name, idnumber, description');
    $cohort_map = [];
    $class_name_map = [];
    $class_count = 0;

    $normalize_class_name = static function (string $rawName, array $siblings = []): string {
        $trimmed = trim($rawName);
        if ($trimmed === '') {
            return '';
        }
        if (preg_match('/^(.+?)[_-](\d{3,4})$/', $trimmed, $m)) {
            $base = trim($m[1]);
            if ($base !== '') {
                return $base;
            }
        }
        if (preg_match('/^(.+?)[_-](\d{2})$/', $trimmed, $m2) && count($siblings) > 1) {
            $base = trim($m2[1]);
            if ($base !== '') {
                $baseLower = mb_strtolower($base);
                $matches = 0;
                foreach ($siblings as $sib) {
                    if (preg_match('/^(.+?)[_-](\d{2})$/', trim((string)$sib), $sm)
                        && mb_strtolower(trim($sm[1])) === $baseLower) {
                        $matches++;
                        if ($matches >= 2) {
                            return $base;
                        }
                    }
                }
            }
        }
        return $trimmed;
    };

    $all_cohort_names = array_map(fn($cr) => (string)$cr->name, array_values($cohorts));

    $stmt_cg_select = $prepare_sql("SELECT `id` FROM `ClassGroup` WHERE `moodleId` = ? OR `name` = ? LIMIT 1");
    $stmt_cg_select_by_name = $prepare_sql("SELECT `id`, `name` FROM `ClassGroup` WHERE `name` = ? LIMIT 1");
    $stmt_cg_update = $prepare_sql("UPDATE `ClassGroup` SET `moodleId` = ?, `name` = ?, `code` = ?, `description` = ?, `updatedAt` = NOW(3) WHERE `id` = ?");
    $stmt_cg_insert = $prepare_sql("INSERT INTO `ClassGroup` (`id`, `moodleId`, `name`, `code`, `description`, `createdAt`, `updatedAt`) VALUES (?, ?, ?, ?, ?, NOW(3), NOW(3))");
    $stmt_cg_insert_auto = $prepare_sql("INSERT INTO `ClassGroup` (`id`, `moodleId`, `name`, `code`, `description`, `createdAt`, `updatedAt`) VALUES (?, NULL, ?, ?, ?, NOW(3), NOW(3))");

    $pdo->beginTransaction();
    foreach ($cohorts as $c) {
        $raw_name = trim($c->name);
        if ($raw_name === '') {
            continue;
        }
        $name = $normalize_class_name($raw_name, $all_cohort_names);
        $class_key = mb_strtolower($name);

        if (isset($class_name_map[$class_key])) {
            $cohort_map[(int)$c->id] = $class_name_map[$class_key];
            continue;
        }

        $is_exact = (mb_strtolower($raw_name) === $class_key);
        $code = $is_exact && !empty($c->idnumber) ? trim($c->idnumber) : $name;
        $desc = $is_exact ? strip_tags((string)($c->description ?? '')) : "Kelas {$name}";

        $stmt_cg_select->execute([(int)$c->id, $name]);
        $row = $stmt_cg_select->fetch();

        if ($row) {
            $cg_id = $row['id'];
            $stmt_cg_update->execute([(int)$c->id, $name, $code, $desc, $cg_id]);
        } else {
            $cg_id = generate_uuid_v4();
            $stmt_cg_insert->execute([$cg_id, (int)$c->id, $name, $code, $desc]);
        }
        $entry = [
            'id' => $cg_id,
            'name' => $name,
        ];
        $cohort_map[(int)$c->id] = $entry;
        $class_name_map[$class_key] = $entry;
        $class_count++;
    }
    $pdo->commit();
    $log_progress("  -> ClassGroup selesai: {$class_count}");

    // 2. SINKRONISASI SISWA & PENGGUNA (MDL_USER)
    $log_progress("Tahap 2: Menyinkronkan User (Siswa, Guru, Admin)...");
    $users = $DB->get_records_select(
        'user',
        'deleted = 0 AND id > 1',
        null,
        'id ASC',
        'id, username, firstname, lastname, email, password, suspended'
    );

    $cohort_members_raw = $DB->get_records_sql("SELECT cm.id, cm.cohortid, cm.userid FROM {cohort_members} cm");
    $user_cohort_map = [];
    foreach ($cohort_members_raw as $cm) {
        $user_cohort_map[(int)$cm->userid] = (int)$cm->cohortid;
    }

    $role_map = [];
    try {
        $role_rows = $DB->get_records_sql("
            SELECT ra.id, ra.userid, r.shortname, r.archetype, ctx.contextlevel
              FROM {role_assignments} ra
              JOIN {role} r ON r.id = ra.roleid
              JOIN {context} ctx ON ctx.id = ra.contextid
        ");
        $role_flags = [];
        foreach ($role_rows as $rr) {
            $ruid = (int)$rr->userid;
            $rshort = strtolower(trim((string)$rr->shortname));
            $rarch = strtolower(trim((string)($rr->archetype ?? '')));
            $ctxlevel = (int)$rr->contextlevel;
            if (!isset($role_flags[$ruid])) {
                $role_flags[$ruid] = [
                    'teacher_role' => false,
                    'system_manager' => false,
                    'other_manager' => false,
                    'proctor' => false,
                ];
            }
            if (in_array($rshort, ['coursecreator', 'editingteacher'], true)
                || in_array($rarch, ['coursecreator', 'editingteacher'], true)) {
                $role_flags[$ruid]['teacher_role'] = true;
            } else if ($rshort === 'manager' || $rarch === 'manager') {
                if ($ctxlevel === CONTEXT_SYSTEM) {
                    $role_flags[$ruid]['system_manager'] = true;
                } else {
                    $role_flags[$ruid]['other_manager'] = true;
                }
            } else if ($rshort === 'teacher' || $rarch === 'teacher') {
                $role_flags[$ruid]['proctor'] = true;
            }
        }
        foreach ($role_flags as $ruid => $f) {
            if ($f['teacher_role']) {
                $role_map[$ruid] = 'TEACHER';
            } else if ($f['system_manager']) {
                $role_map[$ruid] = 'ADMIN';
            } else if ($f['other_manager']) {
                $role_map[$ruid] = 'TEACHER';
            } else if ($f['proctor']) {
                $role_map[$ruid] = 'PROCTOR';
            }
        }
    } catch (Throwable $e) {
        $role_map = [];
    }

    $stmt_user_select = $prepare_sql("SELECT `id`, `passwordHash` FROM `User` WHERE `moodleUserId` = ? OR `username` = ? LIMIT 1");
    $stmt_user_update = $prepare_sql("
        UPDATE `User`
           SET `moodleUserId` = ?,
               `username` = ?,
               `fullName` = ?,
               `passwordHash` = ?,
               `role` = ?,
               `className` = ?,
               `classGroupId` = ?,
               `isActive` = ?,
               `updatedAt` = NOW(3)
         WHERE `id` = ?
    ");
    $stmt_user_insert = $prepare_sql("
        INSERT INTO `User` (`id`, `moodleUserId`, `username`, `fullName`, `passwordHash`, `role`, `className`, `classGroupId`, `roomCode`, `isActive`, `createdAt`, `updatedAt`)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))
    ");

    $hash_algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    $user_count = 0;

    $pdo->beginTransaction();
    foreach ($users as $u) {
        $uid = (int)$u->id;
        $uname = trim($u->username);
        $firstname = trim((string)($u->firstname ?? ''));
        $lastname = trim((string)($u->lastname ?? ''));

        $role = 'STUDENT';
        if (is_siteadmin($uid) || strtolower($uname) === 'admin') {
            $role = 'ADMIN';
        } else if (isset($role_map[$uid])) {
            $role = $role_map[$uid];
        }

        $classGroupId = null;
        $className = null;

        if ($role === 'STUDENT') {
            $fullname = $firstname !== '' ? $firstname : ($lastname !== '' && $lastname !== '-' ? $lastname : $uname);

            if ($lastname !== '' && $lastname !== '-') {
                $normalized_last = $normalize_class_name($lastname);
                $classKey = mb_strtolower($normalized_last);
                if (!isset($class_name_map[$classKey])) {
                    $stmt_cg_select_by_name->execute([$normalized_last]);
                    $cg_existing = $stmt_cg_select_by_name->fetch();
                    if ($cg_existing) {
                        $class_name_map[$classKey] = [
                            'id' => $cg_existing['id'],
                            'name' => $cg_existing['name'],
                        ];
                    } else {
                        $new_cg_id = generate_uuid_v4();
                        $stmt_cg_insert_auto->execute([$new_cg_id, $normalized_last, $normalized_last, "Kelas {$normalized_last}"]);
                        $class_name_map[$classKey] = [
                            'id' => $new_cg_id,
                            'name' => $normalized_last,
                        ];
                        $class_count++;
                    }
                }
                $classGroupId = $class_name_map[$classKey]['id'];
                $className = $class_name_map[$classKey]['name'];
            } else if (isset($user_cohort_map[$uid]) && isset($cohort_map[$user_cohort_map[$uid]])) {
                $classGroupId = $cohort_map[$user_cohort_map[$uid]]['id'];
                $className = $cohort_map[$user_cohort_map[$uid]]['name'];
            }
        } else {
            $fullname = trim($firstname . ($lastname !== '' && $lastname !== '-' ? ' ' . $lastname : ''));
            if ($fullname === '') {
                $fullname = $uname;
            }
        }

        $roomCode = ($role === 'STUDENT') ? 'LAB-01' : null;
        $isActive = $to_db_bool($u->suspended == 0);
        $pwd = !empty($u->password) ? $u->password : password_hash('Aksaventra@2026', $hash_algo);

        $stmt_user_select->execute([$uid, $uname]);
        $urow = $stmt_user_select->fetch();

        if ($urow) {
            $user_uuid = $urow['id'];
            $existing_hash = (string)($urow['passwordHash'] ?? '');
            if (strpos($existing_hash, '$argon2') === 0 && strpos((string)$pwd, '$argon2') !== 0) {
                $pwd = $existing_hash;
            }
            $stmt_user_update->execute([$uid, $uname, $fullname, $pwd, $role, $className, $classGroupId, $isActive, $user_uuid]);
        } else {
            $user_uuid = generate_uuid_v4();
            $stmt_user_insert->execute([$user_uuid, $uid, $uname, $fullname, $pwd, $role, $className, $classGroupId, $roomCode, $isActive]);
        }
        $user_count++;

        if ($user_count % 250 === 0) {
            $pdo->commit();
            $pdo->beginTransaction();
            $log_progress("  -> User diproses: {$user_count}...");
        }
    }
    if ($pdo->inTransaction()) {
        $pdo->commit();
    }
    $log_progress("  -> User selesai: {$user_count}");

    // 2.5. SINKRONISASI BANK SOAL MOODLE (mdl_question + mdl_question_versions -> Question)
    $log_progress("Tahap 2.5: Menyinkronkan Question Bank...");
    $question_count = 0;
    $questions_by_moodle_id = [];
    $answer_keys_by_moodle_id = [];
    $questions_list = [];
    $answer_keys_map = [];

    if ($dbman->table_exists('question')) {
        $hasVersioning = $dbman->table_exists('question_versions')
            && $dbman->table_exists('question_bank_entries');
        $hasAnswersTable = $dbman->table_exists('question_answers');
        $hasNumericalTable = $dbman->table_exists('question_numerical');
        $hasMcOptionsTable = $dbman->table_exists('qtype_multichoice_options');

        $cat_subject_map = [];
        if ($dbman->table_exists('question_categories')) {
            try {
                $cat_rows = $DB->get_records_sql("
                    SELECT qc.id, ctx.contextlevel, ctx.instanceid
                      FROM {question_categories} qc
                      JOIN {context} ctx ON ctx.id = qc.contextid
                ");
                $course_names = [];
                foreach ($courses as $co) {
                    $course_names[(int)$co->id] = trim((string)$co->fullname);
                }
                $cm_course_map = [];
                if ($dbman->table_exists('course_modules')) {
                    $cms = $DB->get_records('course_modules', null, '', 'id, course');
                    foreach ($cms as $cm) {
                        $cm_course_map[(int)$cm->id] = (int)$cm->course;
                    }
                }
                foreach ($cat_rows as $cr) {
                    $cid = 0;
                    if ((int)$cr->contextlevel === CONTEXT_COURSE) {
                        $cid = (int)$cr->instanceid;
                    } else if ((int)$cr->contextlevel === CONTEXT_MODULE && isset($cm_course_map[(int)$cr->instanceid])) {
                        $cid = $cm_course_map[(int)$cr->instanceid];
                    }
                    if ($cid > 0 && isset($course_names[$cid]) && $course_names[$cid] !== '') {
                        $cat_subject_map[(int)$cr->id] = $course_names[$cid];
                    }
                }
            } catch (Throwable $e) {
                $cat_subject_map = [];
            }
        }

        if ($hasVersioning) {
            $raw_questions = $DB->get_records_sql("
                SELECT q.id, q.qtype, q.name, q.questiontext, q.questiontextformat,
                       q.defaultmark, q.generalfeedback, qbe.idnumber AS code,
                       qbe.questioncategoryid
                  FROM {question} q
                  JOIN {question_versions} qv ON qv.questionid = q.id
                  JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid
                  WHERE q.parent = 0
                    AND q.qtype NOT IN ('random', 'description')
                    AND qv.status = 'ready'
                    AND qv.version = (
                        SELECT MAX(v2.version)
                          FROM {question_versions} v2
                         WHERE v2.questionbankentryid = qbe.id
                    )
                  ORDER BY q.id DESC
             ", [], 0, 3000);
        } else {
            $hasLegacyCategory = $dbman->field_exists('question', 'category');
            $hasLegacyHidden = $dbman->field_exists('question', 'hidden');
            $catSelect = $hasLegacyCategory ? ', q.category AS questioncategoryid' : '';
            $hiddenWhere = $hasLegacyHidden ? ' AND q.hidden = 0' : '';
            $raw_questions = $DB->get_records_sql("
                SELECT q.id, q.qtype, q.name, q.questiontext, q.questiontextformat,
                       q.defaultmark, q.generalfeedback{$catSelect}
                  FROM {question} q
                 WHERE q.parent = 0
                   AND q.qtype NOT IN ('random', 'description'){$hiddenWhere}
                 ORDER BY q.id DESC
            ", [], 0, 3000);
        }

        $stmt_q_select = $prepare_sql("SELECT `id` FROM `Question` WHERE `moodleQuestionId` = ? OR `code` = ? LIMIT 1");
        $stmt_q_code_check = $prepare_sql("SELECT `id` FROM `Question` WHERE `code` = ? AND `id` <> ? LIMIT 1");
        $stmt_q_update = $prepare_sql("
            UPDATE `Question`
               SET `moodleQuestionId` = ?,
                   `code` = ?,
                   `subject` = ?,
                   `type` = ?,
                   `stem` = ?,
                   `points` = ?,
                   `tolerance` = ?,
                   `optionsJson` = ?,
                   `explanation` = ?,
                   `updatedAt` = NOW(3)
             WHERE `id` = ?
        ");
        $stmt_q_insert = $prepare_sql("
            INSERT INTO `Question` (`id`, `moodleQuestionId`, `code`, `subject`, `gradeLevel`, `type`, `stem`, `points`, `tolerance`, `optionsJson`, `explanation`, `createdAt`, `updatedAt`)
            VALUES (?, ?, ?, ?, 'UMUM', ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))
        ");

        $labels = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
        $slot = 1;

        $pdo->beginTransaction();
        foreach ($raw_questions as $rq) {
            $qid = (int)$rq->id;
            $points = (float)(!empty($rq->defaultmark) ? $rq->defaultmark : 1.0);
            $answers = $hasAnswersTable
                ? $DB->get_records('question_answers', ['question' => $qid], 'id ASC')
                : [];

            $opts_for_db = [];
            $opts_for_exam = [];
            $idx = 0;
            $positiveCount = 0;
            $correctKeys = [];
            $primaryCorrectKey = 'A';
            $primaryAnswerId = 0;
            $primaryAnswerText = '';
            $bestFraction = -1.0;

            foreach ($answers as $ans) {
                $key = $labels[$idx] ?? (string)($idx + 1);
                $frac = (float)$ans->fraction;
                $isCorrect = $frac > 0.0;
                $clean_ans = clean_moodle_question_html((string)$ans->answer, 'answer', (int)$ans->id);
                if ($isCorrect) {
                    $positiveCount++;
                    $correctKeys[] = $key;
                }
                if ($frac > $bestFraction) {
                    $bestFraction = $frac;
                    $primaryCorrectKey = $key;
                    $primaryAnswerId = (int)$ans->id;
                    $primaryAnswerText = trim(strip_tags($clean_ans));
                }

                $opts_for_db[] = [
                    'id' => 'moodle-ans-' . $ans->id,
                    'label' => $key,
                    'text' => $clean_ans,
                    'fraction' => $frac,
                    'isCorrect' => $isCorrect,
                ];
                $opts_for_exam[] = [
                    'key' => $key,
                    'html' => $clean_ans,
                ];
                $idx++;
            }

            $effectiveType = (string)$rq->qtype;
            if ($effectiveType === 'multichoice') {
                $isSingle = true;
                if ($hasMcOptionsTable) {
                    try {
                        $mcopt = $DB->get_record('qtype_multichoice_options', ['questionid' => $qid]);
                        if ($mcopt && isset($mcopt->single)) {
                            $isSingle = ((int)$mcopt->single === 1);
                        } else if ($positiveCount > 1) {
                            $isSingle = false;
                        }
                    } catch (Throwable $e) {
                        $isSingle = ($positiveCount <= 1);
                    }
                } else if ($positiveCount > 1) {
                    $isSingle = false;
                }
                if (!$isSingle) {
                    $effectiveType = 'mcma';
                }
            }

            $tolerance = null;
            if ($rq->qtype === 'numerical' && $hasNumericalTable) {
                try {
                    $numrec = null;
                    if ($primaryAnswerId > 0) {
                        $numrec = $DB->get_record('question_numerical', ['answer' => $primaryAnswerId]);
                    }
                    if (!$numrec) {
                        $numrec = $DB->get_record('question_numerical', ['question' => $qid], '*', IGNORE_MULTIPLE);
                    }
                    $tolerance = ($numrec && isset($numrec->tolerance) && is_numeric($numrec->tolerance))
                        ? (float)$numrec->tolerance
                        : 0.0;
                } catch (Throwable $e) {
                    $tolerance = 0.0;
                }
            }

            $qcode = (isset($rq->code) && trim((string)$rq->code) !== '')
                ? mb_substr(trim((string)$rq->code), 0, 180)
                : ('MDL-Q-' . $qid);
            $qsubject = (isset($rq->questioncategoryid) && isset($cat_subject_map[(int)$rq->questioncategoryid]))
                ? $cat_subject_map[(int)$rq->questioncategoryid]
                : 'Umum';
            $clean_stem = clean_moodle_question_html((string)$rq->questiontext, 'questiontext', $qid);
            $qexplanation = clean_moodle_question_html((string)($rq->generalfeedback ?? ''), 'generalfeedback', $qid) ?: null;
            $optionsJson = json_encode($opts_for_db, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]';

            $stmt_q_select->execute([$qid, $qcode]);
            $qrow = $stmt_q_select->fetch();

            if ($qrow) {
                $stmt_q_code_check->execute([$qcode, $qrow['id']]);
                if ($stmt_q_code_check->fetch()) {
                    $qcode = 'MDL-Q-' . $qid;
                }
                $stmt_q_update->execute([
                    $qid,
                    $qcode,
                    $qsubject,
                    $effectiveType,
                    $clean_stem,
                    $points,
                    $tolerance,
                    $optionsJson,
                    $qexplanation,
                    $qrow['id'],
                ]);
            } else {
                $stmt_q_insert->execute([
                    generate_uuid_v4(),
                    $qid,
                    $qcode,
                    $qsubject,
                    $effectiveType,
                    $clean_stem,
                    $points,
                    $tolerance,
                    $optionsJson,
                    $qexplanation,
                ]);
            }
            $question_count++;

            $snapshotItem = [
                'questionId' => $qid,
                'type' => $effectiveType,
                'points' => $points,
                'tolerance' => $tolerance,
                'stemHtml' => $clean_stem,
                'options' => $opts_for_exam,
            ];
            $questions_by_moodle_id[$qid] = $snapshotItem;

            if ($effectiveType === 'mcma') {
                $resolvedKey = !empty($correctKeys) ? $correctKeys : [$primaryCorrectKey];
            } else if ($effectiveType === 'numerical') {
                $resolvedKey = [
                    'answer' => is_numeric($primaryAnswerText) ? (float)$primaryAnswerText : 0.0,
                    'tolerance' => $tolerance ?? 0.0,
                ];
            } else {
                $resolvedKey = $primaryCorrectKey;
            }
            $answer_keys_by_moodle_id[$qid] = $resolvedKey;

            if ($slot <= 100) {
                $questions_list[] = array_merge(['slot' => $slot], $snapshotItem);
                $answer_keys_map[(string)$qid] = $resolvedKey;
                $slot++;
            }

            if ($question_count % 250 === 0) {
                $pdo->commit();
                $pdo->beginTransaction();
                $log_progress("  -> Question diproses: {$question_count}...");
            }
        }
        if ($pdo->inTransaction()) {
            $pdo->commit();
        }
    }
    $log_progress("  -> Question selesai: {$question_count}");

    // 3. SINKRONISASI SESI UJIAN (MIRROR SELURUH MOODLE QUIZ + MOD_CBT -> Exam)
    $log_progress("Tahap 3: Menyinkronkan Exam (Quiz + mod_cbt)...");
    $cbt_count = 0;
    $exam_sync_errors = [];
    if ($dbman->table_exists('cbt') || $dbman->table_exists('quiz')) {
        if (!class_exists('\mod_cbt\domain\service\token_generator')) {
            require_once(__DIR__ . '/../classes/domain/service/token_generator.php');
        }
        if (!class_exists('\mod_cbt\application\usecase\manage_exam_schedule')) {
            require_once(__DIR__ . '/../classes/application/usecase/manage_exam_schedule.php');
        }
        $schedule_uc = new \mod_cbt\application\usecase\manage_exam_schedule();
        $schedules = $schedule_uc->list_schedules(0, true);
        if (method_exists($schedule_uc, 'get_last_sync_errors')) {
            $exam_sync_errors = $schedule_uc->get_last_sync_errors();
        }

        $total_schedules = count($schedules);
        $log_progress("  -> Ditemukan {$total_schedules} sesi ujian untuk disinkronkan...");

        $stmt_exam_select = $prepare_sql("SELECT `id` FROM `Exam` WHERE `moodleCbtId` = ? LIMIT 1");
        $stmt_exam_update = $prepare_sql("
            UPDATE `Exam`
               SET `title` = ?,
                   `courseName` = ?,
                   `durationSeconds` = ?,
                   `maxStrikes` = ?,
                   `activeToken` = ?,
                   `tokenExpiresAt` = ?,
                   `timeOpen` = ?,
                   `timeClose` = ?,
                   `questionsJson` = ?,
                   `answerKeysJson` = ?,
                   `updatedAt` = NOW(3)
             WHERE `id` = ?
        ");
        $stmt_exam_insert = $prepare_sql("
            INSERT INTO `Exam` (`id`, `moodleCbtId`, `title`, `courseName`, `durationSeconds`, `maxStrikes`, `sebRequired`, `activeToken`, `tokenExpiresAt`, `questionsJson`, `answerKeysJson`, `timeOpen`, `timeClose`, `createdAt`, `updatedAt`)
            VALUES (?, ?, ?, ?, ?, ?, FALSE, ?, ?, ?, ?, ?, ?, NOW(3), NOW(3))
        ");

        $now_dt = new DateTime();
        $default_open = (clone $now_dt)->format('Y-m-d H:i:s.000');
        $default_close = (clone $now_dt)->modify('+30 days')->format('Y-m-d H:i:s.000');
        $default_token_expiry = (clone $now_dt)->modify('+7 days')->format('Y-m-d H:i:s.000');

        $pdo->beginTransaction();
        foreach ($schedules as $ex) {
            $cbt_id = (int)($ex['id'] ?? 0);
            $title = mb_substr(trim((string)($ex['title'] ?? '')), 0, 190);
            if ($cbt_id <= 0 || $title === '') {
                continue;
            }
            $cid = (int)($ex['course_id'] ?? 0);
            $coursename = mb_substr(
                trim((string)($course_subject_name_map[$cid] ?? ($ex['course_name'] ?? 'Mata Pelajaran'))),
                0,
                190
            );
            $duration = (int)(!empty($ex['duration_seconds']) ? $ex['duration_seconds'] : 5400);
            $maxstrikes = (int)(!empty($ex['max_strikes']) ? $ex['max_strikes'] : 3);
            $token = mb_substr(strtoupper(trim((string)(!empty($ex['active_token']) ? $ex['active_token'] : 'CBT001'))), 0, 10);

            $open_ts = (int)($ex['time_open'] ?? 0);
            $close_ts = (int)($ex['time_close'] ?? 0);
            $t_open = $open_ts > 0 ? (new DateTime("@{$open_ts}"))->format('Y-m-d H:i:s.000') : $default_open;
            $t_close = $close_ts > 0 ? (new DateTime("@{$close_ts}"))->format('Y-m-d H:i:s.000') : $default_close;

            $exam_questions = [];
            $exam_answer_keys = [];
            $q_slot = 1;
            $qids = isset($ex['question_ids']) && is_array($ex['question_ids']) ? $ex['question_ids'] : [];
            foreach ($qids as $rqid) {
                $intQid = (int)$rqid;
                if (isset($questions_by_moodle_id[$intQid])) {
                    $exam_questions[] = array_merge(['slot' => $q_slot++], $questions_by_moodle_id[$intQid]);
                    if (isset($answer_keys_by_moodle_id[$intQid])) {
                        $exam_answer_keys[(string)$intQid] = $answer_keys_by_moodle_id[$intQid];
                    }
                }
            }

            $q_json = json_encode($exam_questions, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]';
            $ak_json = json_encode($exam_answer_keys, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';

            // Gunakan SAVEPOINT agar 1 exam yang gagal tidak membatalkan seluruh transaksi batch di PostgreSQL
            $pdo->exec('SAVEPOINT exam_sp');
            try {
                $stmt_exam_select->execute([$cbt_id]);
                $erow = $stmt_exam_select->fetch();

                if ($erow) {
                    $exam_uuid = $erow['id'];
                    $stmt_exam_update->execute([$title, $coursename, $duration, $maxstrikes, $token, $default_token_expiry, $t_open, $t_close, $q_json, $ak_json, $exam_uuid]);
                } else {
                    $exam_uuid = generate_uuid_v4();
                    $stmt_exam_insert->execute([$exam_uuid, $cbt_id, $title, $coursename, $duration, $maxstrikes, $token, $default_token_expiry, $q_json, $ak_json, $t_open, $t_close]);
                }
                $pdo->exec('RELEASE SAVEPOINT exam_sp');
                $cbt_count++;
            } catch (Throwable $examErr) {
                $pdo->exec('ROLLBACK TO SAVEPOINT exam_sp');
                try {
                    $empty_q = '[]';
                    $empty_ak = '{}';
                    $stmt_exam_select->execute([$cbt_id]);
                    $erow = $stmt_exam_select->fetch();
                    if ($erow) {
                        $stmt_exam_update->execute([$title, $coursename, $duration, $maxstrikes, $token, $default_token_expiry, $t_open, $t_close, $empty_q, $empty_ak, $erow['id']]);
                    } else {
                        $stmt_exam_insert->execute([generate_uuid_v4(), $cbt_id, $title, $coursename, $duration, $maxstrikes, $token, $default_token_expiry, $empty_q, $empty_ak, $t_open, $t_close]);
                    }
                    $pdo->exec('RELEASE SAVEPOINT exam_sp');
                    $cbt_count++;
                    $exam_sync_errors[] = "Exam #{$cbt_id} ({$title}) disinkronkan tanpa inline snapshot: " . $examErr->getMessage();
                } catch (Throwable $retryErr) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT exam_sp');
                    $pdo->exec('RELEASE SAVEPOINT exam_sp');
                    $exam_sync_errors[] = "Exam #{$cbt_id} ({$title}) gagal: " . $retryErr->getMessage();
                }
            }

            if ($cbt_count > 0 && $cbt_count % 100 === 0) {
                $pdo->commit();
                $pdo->beginTransaction();
                $log_progress("  -> Exam diproses: {$cbt_count}/{$total_schedules}...");
            }
        }
        if ($pdo->inTransaction()) {
            $pdo->commit();
        }
    }
    $log_progress("  -> Exam selesai: {$cbt_count}");

    // 7. Sync Moodle Course Enrolments & CBT Roster into Exam Participants (Attempt table with deviceHash='unbound')
    $roster_sync_count = 0;
    if (!empty($schedules)) {
        try {
            $user_uuid_by_moodle = [];
            $u_sql = $is_pgsql
                ? 'SELECT "id", "moodleUserId" FROM "User" WHERE "moodleUserId" IS NOT NULL AND "role" = \'STUDENT\' AND "isActive" = TRUE'
                : 'SELECT id, moodleUserId FROM User WHERE moodleUserId IS NOT NULL AND role = \'STUDENT\' AND isActive = 1';
            foreach ($pdo->query($u_sql)->fetchAll() as $urow) {
                $mid = (int)($urow['moodleUserId'] ?? $urow['moodleuserid'] ?? 0);
                if ($mid > 0) {
                    $user_uuid_by_moodle[$mid] = (string)$urow['id'];
                }
            }

            $exam_uuid_by_cbt = [];
            $e_sql = $is_pgsql
                ? 'SELECT "id", "moodleCbtId" FROM "Exam"'
                : 'SELECT id, moodleCbtId FROM Exam';
            foreach ($pdo->query($e_sql)->fetchAll() as $exrow) {
                $mcid = (int)($exrow['moodleCbtId'] ?? $exrow['moodlecbtid'] ?? 0);
                if ($mcid > 0) {
                    $exam_uuid_by_cbt[$mcid] = (string)$exrow['id'];
                }
            }

            $stmt_roster_upsert = $is_pgsql
                ? $pdo->prepare('
                    INSERT INTO "Attempt" ("id", "examId", "userId", "status", "deviceHash", "ipAddress", "questionOrder", "answersJson", "syncVersion", "syncedToMoodle", "startedAt", "lastHeartbeatAt", "createdAt", "updatedAt")
                    VALUES (?, ?, ?, \'IN_PROGRESS\', \'unbound\', \'0.0.0.0\', \'[]\'::jsonb, \'{}\'::jsonb, 0, FALSE, CURRENT_TIMESTAMP(3), CURRENT_TIMESTAMP(3), CURRENT_TIMESTAMP(3), CURRENT_TIMESTAMP(3))
                    ON CONFLICT ("examId", "userId") DO NOTHING
                ')
                : $pdo->prepare('
                    INSERT IGNORE INTO Attempt (id, examId, userId, status, deviceHash, ipAddress, questionOrder, answersJson, syncVersion, syncedToMoodle, startedAt, lastHeartbeatAt, createdAt, updatedAt)
                    VALUES (?, ?, ?, \'IN_PROGRESS\', \'unbound\', \'0.0.0.0\', \'[]\', \'{}\', 0, 0, NOW(3), NOW(3), NOW(3), NOW(3))
                ');

            $pdo->beginTransaction();
            foreach ($schedules as $ex) {
                $cbt_id = (int)($ex['id'] ?? 0);
                $exam_uuid = $exam_uuid_by_cbt[$cbt_id] ?? '';
                if ($exam_uuid === '') {
                    continue;
                }
                $enrolled_uids = isset($ex['enrolled_user_ids']) && is_array($ex['enrolled_user_ids'])
                    ? $ex['enrolled_user_ids']
                    : [];
                foreach ($enrolled_uids as $muid) {
                    $student_uuid = $user_uuid_by_moodle[(int)$muid] ?? '';
                    if ($student_uuid === '') {
                        continue;
                    }
                    $stmt_roster_upsert->execute([generate_uuid_v4(), $exam_uuid, $student_uuid]);
                    $roster_sync_count += (int)$stmt_roster_upsert->rowCount();
                }
            }
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }
            $log_progress("  -> Peserta terdaftar course ke ujian selesai: {$roster_sync_count} penugasan baru");
        } catch (Throwable $rosterErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $exam_sync_errors[] = 'Roster sync warning: ' . $rosterErr->getMessage();
        }
    }

    if (!empty($cli_db_options['save-config']) && function_exists('set_config')) {
        if (!empty($cli_db_options['db-url'])) {
            set_config('cbt_db_url', trim((string)$cli_db_options['db-url']), 'mod_cbt');
        } else {
            set_config('cbt_db_url', '', 'mod_cbt');
        }
        set_config('cbt_db_driver', $db_target['driver'], 'mod_cbt');
        set_config('cbt_db_host', $dbhost, 'mod_cbt');
        set_config('cbt_db_port', (string)$dbport, 'mod_cbt');
        set_config('cbt_db_name', $cbt_dbname, 'mod_cbt');
        set_config('cbt_db_user', $dbuser, 'mod_cbt');
        set_config('cbt_db_pass', $dbpass, 'mod_cbt');
        set_config('cbt_db_sslmode', $sslmode, 'mod_cbt');
        set_config('cbt_db_ssl_ca', $ssl_ca, 'mod_cbt');
        set_config('cbt_db_schema', $db_schema, 'mod_cbt');
        set_config('cbt_db_timeout', (string)$db_timeout, 'mod_cbt');
    }

    $summary = [
        'success' => empty($exam_sync_errors),
        'message' => 'Sinkronisasi master data Moodle ke Aksaventra CBT berhasil.',
        'database' => [
            'driver' => $db_target['driver'],
            'host' => $dbhost,
            'port' => $dbport,
            'name' => $cbt_dbname,
            'schema' => $is_pgsql ? ($db_schema !== '' ? $db_schema : 'public') : null,
            'sslmode' => $sslmode !== '' ? $sslmode : 'default',
            'is_remote' => $db_target['is_remote'],
            'source' => $db_target['source'],
            'config_saved' => !empty($cli_db_options['save-config']),
        ],
        'counts' => [
            'categories' => $category_count,
            'courses' => $course_count,
            'classes' => $class_count,
            'students' => $user_count,
            'questions' => $question_count,
            'exams' => $cbt_count,
        ],
        'errors' => $exam_sync_errors,
        'timestamp' => time(),
    ];

    cli_writeln(json_encode($summary, JSON_PRETTY_PRINT));
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $err_msg = $e->getMessage();
    fwrite(STDERR, "Error Sinkronisasi: " . $err_msg . "\n");
    if (
        (!isset($db_target) || empty($db_target['is_remote']))
        && (
            strpos($err_msg, 'no such database') !== false
            || strpos($err_msg, 'Connection refused') !== false
            || strpos($err_msg, 'Unknown database') !== false
        )
    ) {
        fwrite(STDERR, "\n[PETUNJUK MULTI-SERVER]\n");
        fwrite(STDERR, "Jika Next.js & database CBT berada di server berbeda:\n");
        fwrite(STDERR, "  1. Sinkronisasi via HTTPS Webhook (tanpa akses DB langsung):\n");
        fwrite(STDERR, "     php cli/sync.php --remote --portal-url=https://DOMAIN_NEXTJS --webhook-secret=SECRET --save-config\n");
        fwrite(STDERR, "  2. Atau koneksi langsung ke remote DB (jika port DB terbuka via LAN/VPN):\n");
        fwrite(STDERR, "     php cli/sync.php --db-url=\"postgresql://USER:PASS@IP_DB:5432/aksaventra_cbt\" --skip-create-db --save-config\n");
    }
    exit(1);
}