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
 * CLI Auto-Configuration for mod_cbt and Next.js integration.
 * Enables web services, configures protocols, provisions CBT external service,
 * generates admin API token, provisions sample exam activity, and synchronizes Next.js .env.
 *
 * @package    mod_cbt
 * @copyright  2026 Aksaventra
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// Locate config.php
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

require_once($CFG->libdir . '/clilib.php');
require_once($CFG->dirroot . '/mod/cbt/lib.php');

list($options, $unrecognized) = cli_get_params(
    [
        'help' => false,
        'portal-url' => null,
        'nextjs-url' => null,
        'webhook-secret' => null,
        'env-file' => null,
        'remote' => false,
        'skip-db-sync' => false,
        'force-db-sync' => false,
    ],
    [
        'h' => 'help',
    ]
);

if (!empty($unrecognized)) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

if (!empty($options['help'])) {
    $help = "Aksaventra CBT Auto-Configuration Engine (Single-Server & Multi-Server).

Opsi:
  -h, --help                     Tampilkan bantuan ini.
      --portal-url=<URL>         URL Portal/Dashboard Next.js CBT (contoh: https://cbt.sekolah.sch.id).
                                 Jika tidak diisi, mempertahankan nilai yang sudah tersimpan di Moodle
                                 (default awal: http://localhost:3000).
      --nextjs-url=<URL>         URL Halaman Ujian Next.js CBT (default otomatis: <portal-url>/exam).
      --webhook-secret=<SECRET>  Secret untuk header X-Moodle-Webhook-Secret.
                                 Harus sama dengan MOODLE_WEBHOOK_SECRET di server Next.js.
      --env-file=<PATH>          Path tambahan ke file .env Next.js (jika berada di server yang sama).
      --remote                   Mode Multi-Server (Next.js & DB CBT berada di server berbeda).
                                 Melewati update .env lokal dan direct DB sync.php, lalu menampilkan
                                 blok .env siap salin untuk server Next.js.
      --skip-db-sync             Lewati sinkronisasi database langsung (cli/sync.php).
      --force-db-sync            Paksa jalankan cli/sync.php (misal saat CBT_DB_HOST diset manual).

Contoh (Server Terpisah / Production):
  sudo -u www-data php autoconfig.php \\
    --portal-url=https://cbt.sekolah.sch.id \\
    --webhook-secret=GANTI_SECRET_KUAT_ANDA \\
    --remote

Contoh (Single-Server / Portable):
  php autoconfig.php
";
    cli_writeln($help);
    exit(0);
}

cli_heading("Aksaventra CBT Auto-Configuration Engine");

global $DB, $CFG;

$is_local_url = function ($url) {
    $host = strtolower((string)parse_url((string)$url, PHP_URL_HOST));
    return $host === '' || $host === 'localhost' || $host === '127.0.0.1' || $host === '::1';
};

// 1. Enable Global Web Services, REST protocol, and CBT-friendly password policy
cli_writeln("[1/8] Mengaktifkan Web Services, REST Protocol, & menonaktifkan Password Policy ketat untuk CBT...");
set_config('enablewebservices', 1);
set_config('enablewsdocumentation', 1);
set_config('webserviceprotocols', 'rest');
set_config('passwordpolicy', 0);
set_config('passwordpolicycheckonlogin', 0);

// 2. Configure mod_cbt Settings (preserve existing non-empty values unless explicitly overridden via CLI)
cli_writeln("[2/8] Mengonfigurasi parameter mod_cbt...");
$existing_portal_url = trim((string)get_config('mod_cbt', 'portal_url'));
$existing_nextjs_url = trim((string)get_config('mod_cbt', 'nextjs_url'));
$existing_webhook_secret = trim((string)get_config('mod_cbt', 'webhook_secret'));
$existing_timelimit = get_config('mod_cbt', 'default_timelimit');
$existing_maxstrikes = get_config('mod_cbt', 'default_maxstrikes');

$cli_portal_url = (is_string($options['portal-url']) && trim($options['portal-url']) !== '')
    ? rtrim(trim($options['portal-url']), '/')
    : null;
$cli_nextjs_url = (is_string($options['nextjs-url']) && trim($options['nextjs-url']) !== '')
    ? rtrim(trim($options['nextjs-url']), '/')
    : null;
$cli_webhook_secret = (is_string($options['webhook-secret']) && trim($options['webhook-secret']) !== '')
    ? trim($options['webhook-secret'])
    : null;

if ($cli_portal_url !== null) {
    $portal_url = $cli_portal_url;
} elseif ($existing_portal_url !== '') {
    $portal_url = rtrim($existing_portal_url, '/');
} else {
    $portal_url = 'http://localhost:3000';
}

if ($cli_nextjs_url !== null) {
    $nextjs_url = $cli_nextjs_url;
} elseif ($cli_portal_url !== null) {
    $nextjs_url = $portal_url . '/exam';
} elseif ($existing_nextjs_url !== '') {
    $nextjs_url = rtrim($existing_nextjs_url, '/');
} else {
    $nextjs_url = $portal_url . '/exam';
}

if ($cli_webhook_secret !== null) {
    $webhook_secret = $cli_webhook_secret;
} elseif ($existing_webhook_secret !== '') {
    $webhook_secret = $existing_webhook_secret;
} else {
    $webhook_secret = 'aksaventra_sync_secret_2026';
}

set_config('portal_url', $portal_url, 'mod_cbt');
set_config('nextjs_url', $nextjs_url, 'mod_cbt');
set_config('webhook_secret', $webhook_secret, 'mod_cbt');
if ($existing_timelimit === false || $existing_timelimit === '' || $existing_timelimit === null) {
    set_config('default_timelimit', 7200, 'mod_cbt');
}
if ($existing_maxstrikes === false || $existing_maxstrikes === '' || $existing_maxstrikes === null) {
    set_config('default_maxstrikes', 3, 'mod_cbt');
}
if (!empty($options['remote']) && function_exists('set_config')) {
    set_config('cbt_sync_mode', 'remote', 'mod_cbt');
}
cli_writeln("  -> Portal URL : {$portal_url}");
cli_writeln("  -> Exam URL   : {$nextjs_url}");

// 3. Register External Service: mod_cbt_service (MUST set component = 'mod_cbt' so Moodle upgrade.php never throws installserviceshortnameerror)
cli_writeln("[3/8] Mendaftarkan External Service mod_cbt_service...");
$service = $DB->get_record('external_services', ['shortname' => 'mod_cbt_service']);
if (!$service) {
    // Periksa apakah service bernama 'CBT Examination Service' sudah ada tetapi belum memiliki shortname
    $existing_by_name = $DB->get_record('external_services', ['name' => 'CBT Examination Service']);
    if ($existing_by_name) {
        $existing_by_name->shortname = 'mod_cbt_service';
        $existing_by_name->component = 'mod_cbt';
        $existing_by_name->enabled = 1;
        $existing_by_name->restrictedusers = 0;
        $existing_by_name->timemodified = time();
        $DB->update_record('external_services', $existing_by_name);
        $service = $existing_by_name;
        cli_writeln("  -> Service CBT Examination Service diperbarui dengan shortname mod_cbt_service (ID: {$service->id}).");
    } else {
        $service = new stdClass();
        $service->name = 'CBT Examination Service';
        $service->shortname = 'mod_cbt_service';
        $service->component = 'mod_cbt';
        $service->restrictedusers = 0;
        $service->enabled = 1;
        $service->timecreated = time();
        $service->timemodified = time();
        $service->id = $DB->insert_record('external_services', $service);
        cli_writeln("  -> Service mod_cbt_service berhasil dibuat (ID: {$service->id}).");
    }
} else {
    $service->name = 'CBT Examination Service';
    $service->component = 'mod_cbt';
    $service->enabled = 1;
    $service->restrictedusers = 0;
    $service->timemodified = time();
    $DB->update_record('external_services', $service);
    cli_writeln("  -> Service mod_cbt_service aktif (ID: {$service->id}).");
}

// 4. Attach all required functions to mod_cbt_service
$required_functions = [
    'mod_cbt_get_exam_manifest' => 'mod_cbt\external\get_exam_manifest',
    'mod_cbt_sync_batch_answers' => 'mod_cbt\external\sync_batch_answers',
    'mod_cbt_report_violation' => 'mod_cbt\external\report_violation',
    'mod_cbt_submit_exam' => 'mod_cbt\external\submit_exam',
    'mod_cbt_proctor_control' => 'mod_cbt\external\proctor_control',
    'mod_cbt_manage_schedule' => 'mod_cbt\external\manage_schedule',
    'mod_cbt_manage_roster' => 'mod_cbt\external\manage_roster',
    'mod_cbt_get_proctor_stream' => 'mod_cbt\external\get_proctor_stream',
    'mod_cbt_get_recapitulation' => 'mod_cbt\external\get_recapitulation',
    'mod_cbt_manage_groups' => 'mod_cbt\external\manage_groups',
    'mod_cbt_assign_group_to_exam' => 'mod_cbt\external\assign_group_to_exam',
    'mod_cbt_import_export' => 'mod_cbt\external\import_export',
    'mod_cbt_sync_master' => 'mod_cbt\external\sync_master',
    'core_webservice_get_site_info' => 'core_webservice_external',
];
$total_funcs = count($required_functions);
cli_writeln("[4/8] Mendaftarkan {$total_funcs} fungsi API headless ke mod_cbt_service...");

$linked_funcs = 0;
foreach ($required_functions as $func_name => $classname) {
    // Check if function exists in mdl_external_functions
    $f_rec = $DB->get_record('external_functions', ['name' => $func_name]);
    if (!$f_rec) {
        $f_rec = new stdClass();
        $f_rec->name = $func_name;
        $f_rec->classname = $classname;
        if ($func_name === 'core_webservice_get_site_info') {
            $f_rec->methodname = 'get_site_info';
            $f_rec->classpath = 'webservice/externallib.php';
            $f_rec->component = 'moodle';
            $f_rec->services = '';
        } else {
            $f_rec->methodname = 'execute';
            $f_rec->classpath = '';
            $f_rec->component = 'mod_cbt';
            $f_rec->services = 'mod_cbt_service';
        }
        $f_rec->capabilities = '';
        $f_rec->id = $DB->insert_record('external_functions', $f_rec);
    }

    // Link function to service in mdl_external_services_functions
    $link = $DB->get_record('external_services_functions', [
        'externalserviceid' => $service->id,
        'functionname' => $func_name,
    ]);
    if (!$link) {
        $link = new stdClass();
        $link->externalserviceid = $service->id;
        $link->functionname = $func_name;
        $DB->insert_record('external_services_functions', $link);
    }
    $linked_funcs++;
}

// Also link standard Moodle fallback functions (core_enrol_get_enrolled_users, mod_quiz_get_quizzes_by_courses) when available
$optional_core_functions = [
    'core_enrol_get_enrolled_users',
    'mod_quiz_get_quizzes_by_courses',
];
foreach ($optional_core_functions as $core_fn) {
    if ($DB->record_exists('external_functions', ['name' => $core_fn])) {
        $opt_link = $DB->get_record('external_services_functions', [
            'externalserviceid' => $service->id,
            'functionname' => $core_fn,
        ]);
        if (!$opt_link) {
            $opt_link = new stdClass();
            $opt_link->externalserviceid = $service->id;
            $opt_link->functionname = $core_fn;
            $DB->insert_record('external_services_functions', $opt_link);
        }
        $linked_funcs++;
    }
}
cli_writeln("  -> {$linked_funcs} fungsi API berhasil dihubungkan ke mod_cbt_service.");

// 5. Generate / Fetch Permanent Admin API Token
cli_writeln("[5/8] Menginisialisasi Permanent Admin Token API...");
$admin = get_admin();
if (!$admin) {
    $admin = $DB->get_record('user', ['username' => 'admin']);
}
if (!$admin) {
    $admin = $DB->get_record('user', ['id' => 2]); // Fallback first non-guest user
}

$token_record = $DB->get_record('external_tokens', [
    'userid' => $admin->id,
    'externalserviceid' => $service->id,
    'tokentype' => 0, // EXTERNAL_TOKEN_PERMANENT
]);

if (!$token_record) {
    $new_token = md5(uniqid('cbt_admin_', true)) . bin2hex(random_bytes(8));
    $token_record = new stdClass();
    $token_record->token = $new_token;
    $token_record->privatetoken = null;
    $token_record->tokentype = 0; // EXTERNAL_TOKEN_PERMANENT
    $token_record->userid = $admin->id;
    $token_record->externalserviceid = $service->id;
    $token_record->contextid = 1; // System context
    $token_record->creatorid = $admin->id;
    $token_record->timecreated = time();
    $token_record->validuntil = 0;
    $token_record->lastaccess = 0;
    $token_record->id = $DB->insert_record('external_tokens', $token_record);
    cli_writeln("  -> Token Baru Dibuat: {$token_record->token}");
} else {
    cli_writeln("  -> Token Aktif Ditemukan: {$token_record->token}");
}

// 6. Auto-provision Course & CBT Exam Instance (if none exists)
cli_writeln("[6/8] Memeriksa ketersediaan Sesi Ujian CBT Default...");
$cbt_count = $DB->count_records('cbt');
if ($cbt_count == 0) {
    cli_writeln("  -> Membuat Kursus & Sesi Ujian CBT Default...");
    
    // Check or create default course
    $courses = $DB->get_records_select('course', 'id > 1', null, 'id ASC', '*', 0, 1);
    $course = !empty($courses) ? reset($courses) : null;
    if (!$course) {
        $course = new stdClass();
        $course->category = 1;
        $course->fullname = 'Aksaventra CBT';
        $course->shortname = 'AKSAVENTRA-CBT';
        $course->summary = 'Sesi Ujian Berbasis Komputer Resmi Aksaventra CBT';
        $course->format = 'topics';
        $course->numsections = 1;
        $course->startdate = time();
        $course->visible = 1;
        $course->timecreated = time();
        $course->timemodified = time();
        $course->id = $DB->insert_record('course', $course);
    }

    // Get module ID of 'cbt'
    $module = $DB->get_record('modules', ['name' => 'cbt']);
    if ($module) {
        // Create CBT instance
        $cbt = new stdClass();
        $cbt->course = $course->id;
        $cbt->name = 'Simulasi Ujian CBT Aksaventra';
        $cbt->intro = '<p>Selamat datang di sesi ujian CBT Aksaventra. Kerjakan dengan jujur dan tertib.</p>';
        $cbt->introformat = FORMAT_HTML;
        $cbt->timeopen = 0;
        $cbt->timeclose = 0;
        $cbt->timelimit = 7200; // 120 menit
        $cbt->maxstrikes = 3;
        $cbt->active_token = '123456';
        $cbt->tokensecret = bin2hex(random_bytes(16));
        $cbt->grade = 100.00;
        $cbt->timecreated = time();
        $cbt->timemodified = time();
        $cbt->id = $DB->insert_record('cbt', $cbt);

        // Create Course Module
        $cm = new stdClass();
        $cm->course = $course->id;
        $cm->module = $module->id;
        $cm->instance = $cbt->id;
        $cm->section = 1;
        $cm->idnumber = 'cbt_' . $cbt->id;
        $cm->added = time();
        $cm->visible = 1;
        $cm->visibleold = 1;
        $cm->groupmode = 0;
        $cm->groupingid = 0;
        $cm->id = $DB->insert_record('course_modules', $cm);

        // Grade item
        cbt_grade_item_update($cbt);

        cli_writeln("  -> Sesi '{$cbt->name}' berhasil dibuat otomatis (CBT ID: {$cbt->id}, Course Module ID: {$cm->id}).");
    }
} else {
    cli_writeln("  -> {$cbt_count} sesi ujian CBT sudah tersedia di sistem.");
}

// 7. Synchronize Next.js .env (local single-server) or print ready-to-copy .env (remote multi-server)
cli_writeln("[7/8] Menyinkronkan konfigurasi ke frontend Next.js (aksaventra-cbt)...");
$moodle_parent = dirname($CFG->dirroot);
$base_dir = dirname(dirname(dirname(__DIR__)));
$env_targets = [];
if (is_string($options['env-file']) && trim($options['env-file']) !== '') {
    $env_targets[] = trim($options['env-file']);
}
$env_targets = array_values(array_unique(array_merge($env_targets, [
    'D:/Project/Website/aksaventra-cbt/.env',
    $moodle_parent . '/aksaventra-dist/.env',
    $moodle_parent . '/.aksaventra_rt/aksaventra-dist/.env',
    $base_dir . '/aksaventra-dist/.env',
    $base_dir . '/.aksaventra_rt/aksaventra-dist/.env',
])));

$first_cbt_rows = $DB->get_records('cbt', null, 'id ASC', 'id', 0, 1);
$default_cbt_id = !empty($first_cbt_rows) ? (string)reset($first_cbt_rows)->id : '1';

$wwwroot = !empty($CFG->wwwroot) ? rtrim((string)$CFG->wwwroot, '/') : 'http://localhost:8080';
$endpoint = $wwwroot . '/webservice/rest/server.php';
$token = $token_record->token;

$configs = [
    'NEXT_PUBLIC_MOODLE_URL' => $wwwroot,
    'MOODLE_WS_ENDPOINT' => $endpoint,
    'MOODLE_WS_TOKEN' => $token,
    'MOODLE_WEBHOOK_SECRET' => $webhook_secret,
    'NEXT_PUBLIC_DEFAULT_CBT_ID' => $default_cbt_id,
];

$env_updated_count = 0;
if (empty($options['remote'])) {
    foreach ($env_targets as $nextjs_env_path) {
        if (file_exists($nextjs_env_path) && is_writable($nextjs_env_path)) {
            $env_content = file_get_contents($nextjs_env_path);
            foreach ($configs as $k => $v) {
                $replacement = $k . '="' . $v . '"';
                if (preg_match("/^{$k}=.*$/m", $env_content)) {
                    $env_content = preg_replace_callback(
                        "/^{$k}=.*$/m",
                        function () use ($replacement) {
                            return $replacement;
                        },
                        $env_content
                    );
                } else {
                    $env_content .= "\n" . $replacement;
                }
            }
            file_put_contents($nextjs_env_path, $env_content);
            $env_updated_count++;
            cli_writeln("  -> File {$nextjs_env_path} berhasil diperbarui dengan Token API dan Endpoint!");
        }
    }
}

$is_local_portal = $is_local_url($portal_url);
$is_remote_mode = !empty($options['remote']) || !$is_local_portal || $env_updated_count === 0;

if ($env_updated_count === 0) {
    cli_writeln("  -> Mode Multi-Server / Remote Next.js terdeteksi (tidak ada file .env Next.js lokal yang diperbarui).");
    cli_writeln("  -> Salin konfigurasi berikut ke file .env di server Next.js (aksaventra-cbt):");
    cli_writeln("----------------------------------------------------------------------");
    foreach ($configs as $k => $v) {
        cli_writeln("{$k}=\"{$v}\"");
    }
    cli_writeln("----------------------------------------------------------------------");
    if ($is_local_portal) {
        cli_writeln("  [TIP] Portal URL saat ini masih '{$portal_url}'. Agar webhook real-time dari Moodle terkirim ke server Next.js, jalankan ulang dengan:");
        cli_writeln("        php autoconfig.php --portal-url=https://DOMAIN_NEXTJS_ANDA --webhook-secret=\"{$webhook_secret}\" --remote");
    }
}

if (class_exists('\mod_cbt\observer') && !empty($admin->id) && (!$is_remote_mode || !$is_local_portal)) {
    \mod_cbt\observer::dispatch('user', 'updated', (int)$admin->id);
}

// 8. Direct DB sync (ONLY for single-server local setups or explicit CBT_DB_HOST / --force-db-sync)
$sync_script = __DIR__ . '/sync.php';
$has_explicit_cbt_db = trim((string)getenv('CBT_DB_HOST')) !== '';
$should_run_db_sync = false;

if (!empty($options['skip-db-sync']) || !empty($options['remote'])) {
    $should_run_db_sync = false;
} elseif (!empty($options['force-db-sync']) || $has_explicit_cbt_db) {
    $should_run_db_sync = true;
} elseif ($env_updated_count > 0 && $is_local_portal) {
    $should_run_db_sync = true;
}

if ($should_run_db_sync && file_exists($sync_script)) {
    cli_writeln("[8/8] Menjalankan sinkronisasi langsung akun Admin, Siswa, Kelas, Soal & Ujian ke database Aksaventra CBT...");
    if (!defined('CBT_SYNC_INCLUDED')) {
        define('CBT_SYNC_INCLUDED', true);
    }
    include($sync_script);
} else {
    cli_writeln("[8/8] Melewati sinkronisasi database langsung (cli/sync.php), Next.js & DB berada di server terpisah.");
    cli_writeln("  -> Untuk sinkronisasi awal lintas server, klik tombol 'Sinkronkan Moodle' di Dashboard Admin Next.js");
    cli_writeln("     (atau panggil POST {$portal_url}/api/sync/moodle) yang menggunakan REST WebService (mod_cbt_sync_master).");
    cli_writeln("  -> Jika database Next.js memang dapat diakses lewat jaringan/VPN, set env CBT_DB_HOST lalu jalankan dengan --force-db-sync.");
}

cli_heading("KONFIGURASI OTOMATIS SELESAI DENGAN SUKSES!");
if ($is_remote_mode) {
    cli_writeln("Moodle WebService API (mod_cbt_service) & Token telah siap digunakan oleh server Next.js terpisah.");
} else {
    cli_writeln("Moodle Backend dan Next.js Frontend kini telah terhubung secara otomatis.");
}
