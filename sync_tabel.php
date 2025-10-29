<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);
date_default_timezone_set('Asia/Jakarta');

// === Konfigurasi database ===
$source = [
    'db'   => 'nur_insani',
    'host' => '192.168.88.4'
];

$target = [
    'db'   => 'db_mobcol',
    'host' => 'localhost'
];

// === Path binary MySQL di Linux ===
$mysqlPath = '/usr/bin/mysql';
$mysqldumpPath = '/usr/bin/mysqldump';
$myCnf = '/home/serverni/.my.cnf';

// === Tabel yang disinkronkan ===
$tables = [
    'data_bukti_setor_report',
    'data_calon_loan_report',
    'data_loan_report',
    'data_murab_report',
    'data_nisbah_report'
];

// === Folder dump ===
$backupDir = __DIR__ . '/dump';
if (!is_dir($backupDir)) mkdir($backupDir, 0777, true);

$timestamp = date('Ymd_His');
$logFile = "$backupDir/sync_log_$timestamp.txt";
$start = microtime(true);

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

// === Proses Sinkronisasi ===
$log = "=== Sinkronisasi dimulai: " . date('Y-m-d H:i:s') . " ===\n";

foreach ($tables as $table) {
    $file = "$backupDir/{$table}_$timestamp.sql";
    $log .= "\n📦 Memproses tabel: $table\n";

    // 1️⃣ Dump dari Server A
    $dumpCmd = sprintf(
        'HOME=/home/serverni %s --defaults-file=%s --single-transaction --quick --add-drop-table --skip-column-statistics --lock-tables=false -h%s %s %s > %s 2>&1',
        $mysqldumpPath,
        $myCnf,
        $source['host'],
        $source['db'],
        $table,
        $file
    );

    exec($dumpCmd, $output, $resultCode);

    if ($resultCode !== 0 || !file_exists($file) || filesize($file) === 0) {
        $log .= "❌ Gagal dump tabel $table\n";
        sendWa("⚠ Gagal dump tabel $table dari Server A.");
        continue;
    }

    // 2️⃣ Import ke Server B (local)
    $importCmd = sprintf(
        'HOME=/home/serverni %s --defaults-file=%s -h%s %s < %s 2>&1',
        $mysqlPath,
        $myCnf,
        $target['host'],
        $target['db'],
        $file
    );

    exec($importCmd, $output, $resultCode);

    if ($resultCode !== 0) {
        $log .= "❌ Gagal import tabel $table ke Server B\n";
        sendWa("⚠ Gagal import tabel $table ke Server B.");
        continue;
    }

    $log .= "✅ Sukses sinkron tabel: $table\n";
}

// === Selesai ===
$duration = round((microtime(true) - $start) / 60, 2);
$log .= "\n=== Sinkronisasi selesai dalam {$duration} menit ===\n";
file_put_contents($logFile, $log);

// === Notifikasi selesai ===
sendWa("✅ Sinkronisasi selesai pukul " . date('H:i') . "\nDurasi: {$duration} menit\nSemua tabel berhasil disinkron ✅");

// === Hapus file dump lama (>3 hari) ===
foreach (glob("$backupDir/*.sql") as $f) {
    if (filemtime($f) < time() - (3 * 86400)) unlink($f);
}