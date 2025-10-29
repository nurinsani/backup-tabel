<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

date_default_timezone_set('Asia/Jakarta');

// === Konfigurasi Database ===
$source = [
    'host' => '192.168.88.4',
    'user' => 'api',
    'pass' => 'anaskorti',
    'db'   => 'nur_insani'
];

$target = [
    'host' => 'localhost',
    'user' => 'root',
    'pass' => 'serverni',
    'db'   => 'db_mobcol'
];

$tables = [
    'data_bukti_setor_report',
    'data_calon_loan_report',
    'data_loan_report',
    'data_murab_report',
    'data_nisbah_report'
];

$backupDir = __DIR__ . '/dump';
if (!is_dir($backupDir)) mkdir($backupDir, 0777, true);

$timestamp = date('Ymd_His');
$logFile = "$backupDir/sync_log_$timestamp.txt";
$start = microtime(true);

$mysqlPath = (PHP_OS_FAMILY === 'Windows')
    ? '"C:\\AppServ\\MySQL\\bin\\mysql.exe"'
    : '/usr/bin/mysql';
$mysqldumpPath = (PHP_OS_FAMILY === 'Windows')
    ? '"C:\\AppServ\\MySQL\\bin\\mysqldump.exe"'
    : '/usr/bin/mysqldump';

// === Fungsi kirim WA ===
function sendWa($message)
{
    $payload = [
        'number' => '6281222834657',
        'message' => $message
    ];

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'http://192.168.88.151:3000/send-message',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ["Content-Type: application/json"]
    ]);
    curl_exec($ch);
    curl_close($ch);
}

// === Proses sinkronisasi ===
$log = "=== Sinkronisasi dimulai: " . date('Y-m-d H:i:s') . " ===\n";

foreach ($tables as $table) {
    $file = "$backupDir/{$table}_$timestamp.sql";
    $cleanFile = "$file.cleaned.sql";
    $log .= "\nMemproses tabel: $table\n";

    // 1️⃣ Dump dari Server A
    $dumpCmd = sprintf(
        '%s --single-transaction --quick --skip-comments --add-drop-table --lock-tables=false -h%s -u%s -p%s %s %s > "%s" 2>&1',
        $mysqldumpPath,
        $source['host'],
        $source['user'],
        $source['pass'],
        $source['db'],
        $table,
        $file
    );

    exec($dumpCmd, $output, $dumpCode);
    if ($dumpCode !== 0 || !file_exists($file) || filesize($file) == 0) {
        $log .= "❌ Gagal dump tabel $table\n";
        sendWa("⚠ Gagal dump tabel $table dari Server A.");
        continue;
    }

    // 🔍 Bersihkan file dari warning
    $lines = file($file);
    $filtered = array_filter($lines, fn($line) => !preg_match('/^(WARNING|ERROR|Note|--)/i', $line));
    file_put_contents($cleanFile, implode("", $filtered));

    // 2️⃣ Import ke Server B
    $importCmd = sprintf(
        '%s -h%s -u%s -p%s %s < "%s" 2>&1',
        $mysqlPath,
        $target['host'],
        $target['user'],
        $target['pass'],
        $target['db'],
        $cleanFile
    );

    exec($importCmd, $importOutput, $importCode);
    if ($importCode !== 0) {
        $log .= "❌ Gagal import tabel $table\n";
        sendWa("⚠ Gagal import tabel $table ke Server B.");
    } else {
        $log .= "✅ Sukses sinkron tabel: $table\n";
    }

    unlink($cleanFile);
}

$duration = round((microtime(true) - $start) / 60, 2);
$log .= "\n=== Sinkronisasi selesai dalam {$duration} menit ===\n";
file_put_contents($logFile, $log);

sendWa("✅ Sinkronisasi selesai pukul " . date('H:i') . "\nDurasi: {$duration} menit\nServer B OK ✅");

// === Hapus dump lama (>3 hari) ===
foreach (glob("$backupDir/*.sql") as $f) {
    if (filemtime($f) < time() - (3 * 86400)) unlink($f);
}
?>