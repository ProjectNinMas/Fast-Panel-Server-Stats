<?php
/*
 * server_stats.php - server hardware and software report, written as a .txt
 * file in the same folder as this script.
 *
 * Works on any Linux server, whatever its folder layout: it finds everything
 * itself (from /proc, /sys and, where allowed, a few shell commands) and
 * skips quietly whatever a host does not allow.
 *
 * HOW TO RUN (FASTPANEL or any panel)
 *   Best: a scheduled task (cron) that runs   php /full/path/to/server_stats.php
 *   or a terminal:                            php server_stats.php
 *   Run from the command line it reads the most, because a website's PHP is
 *   often fenced in (open_basedir) and cannot see /proc.
 *
 *   From a browser it is OFF, because anyone who found the address could read
 *   your server's details. To allow it, put a long secret in WEB_KEY below and
 *   open  https://yoursite/server_stats.php?key=that-secret
 *
 * The report leaves out IP addresses, MAC addresses and anything secret, so the
 * .txt can be shared. Delete the .txt (and this script) from a website folder
 * when you are done.
 */

const WEB_KEY = '';          // empty = browser runs refused; see above
const CPU_SAMPLE_SECONDS = 1; // how long to measure CPU and disk/network activity

// ---------------------------------------------------------------- guard
$cli = (PHP_SAPI === 'cli');
if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    $given = isset($_GET['key']) ? (string)$_GET['key'] : '';
    if (WEB_KEY === '' || !hash_equals(WEB_KEY, $given)) {
        http_response_code(403);
        echo "Refused. Run this from the command line, or set WEB_KEY in the script and pass ?key=.\n";
        exit;
    }
}
@set_time_limit(60);

// ---------------------------------------------------------------- helpers
$out = [];
function line($s = '') { global $out; $out[] = $s; }
function head($s) { line(''); line(str_repeat('=', 70)); line(' ' . strtoupper($s)); line(str_repeat('=', 70)); }
function kv($k, $v) { line(str_pad($k, 26) . ': ' . ($v === null || $v === '' ? 'not available' : $v)); }

function shell_ok() {
    static $ok = null;
    if ($ok !== null) { return $ok; }
    $off = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    $ok = function_exists('shell_exec') && !in_array('shell_exec', $off, true);
    return $ok;
}
function sh($cmd) {
    if (!shell_ok()) { return null; }
    $r = @shell_exec($cmd . ' 2>/dev/null');
    return ($r === null || $r === false) ? null : rtrim((string)$r);
}
// Reads a file directly, or through the shell when open_basedir blocks it.
function rd($path) {
    $r = @file_get_contents($path);
    if ($r !== false) { return $r; }
    $r = sh('cat ' . escapeshellarg($path));
    return $r === null ? null : $r;
}
function bytes($n) {
    if ($n === null || $n === false) { return null; }
    $u = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    $i = 0;
    $n = (float)$n;
    while ($n >= 1024 && $i < count($u) - 1) { $n /= 1024; $i++; }
    return ($i === 0 ? (string)(int)$n : number_format($n, 2)) . ' ' . $u[$i];
}
function dur($s) {
    $s = (int)$s;
    $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60);
    return ($d ? $d . 'd ' : '') . $h . 'h ' . $m . 'm';
}
function meminfo() {
    $t = rd('/proc/meminfo');
    $m = [];
    if ($t === null) { return $m; }
    foreach (explode("\n", $t) as $l) {
        if (preg_match('/^(\w+(?:\(\w+\))?):\s+(\d+)(?:\s+kB)?/', $l, $x)) { $m[$x[1]] = (int)$x[2] * 1024; }
    }
    return $m;
}
function cpu_times() {
    $t = rd('/proc/stat');
    if ($t === null || !preg_match('/^cpu\s+(.+)$/m', $t, $x)) { return null; }
    $v = array_map('intval', preg_split('/\s+/', trim($x[1])));
    $idle = $v[3] + (isset($v[4]) ? $v[4] : 0);
    return [array_sum(array_slice($v, 0, 8)), $idle, isset($v[4]) ? $v[4] : 0, isset($v[7]) ? $v[7] : 0];
}
function disk_io() {
    $t = rd('/proc/diskstats');
    $r = [];
    if ($t === null) { return $r; }
    foreach (explode("\n", trim($t)) as $l) {
        $f = preg_split('/\s+/', trim($l));
        if (count($f) < 14) { continue; }
        if (preg_match('/^(loop|ram|sr|fd|dm-|zram)/', $f[2]) || preg_match('/^(sd[a-z]+|vd[a-z]+|xvd[a-z]+|hd[a-z]+)\d+$|^nvme\d+n\d+p\d+$|^mmcblk\d+p\d+$/', $f[2])) { continue; }
        $r[$f[2]] = [(int)$f[5] * 512, (int)$f[9] * 512, (int)$f[3], (int)$f[7]];
    }
    return $r;
}
function net_io() {
    $t = rd('/proc/net/dev');
    $r = [];
    if ($t === null) { return $r; }
    foreach (explode("\n", $t) as $l) {
        if (!preg_match('/^\s*([^:\s]+):\s*(.+)$/', $l, $x) || $x[1] === 'lo') { continue; }
        $f = preg_split('/\s+/', trim($x[2]));
        $r[$x[1]] = [(int)$f[0], (int)$f[8]];
    }
    return $r;
}

// ---------------------------------------------------------------- sample over a second
$c1 = cpu_times(); $d1 = disk_io(); $n1 = net_io(); $t1 = microtime(true);
sleep(CPU_SAMPLE_SECONDS);
$c2 = cpu_times(); $d2 = disk_io(); $n2 = net_io(); $span = max(0.001, microtime(true) - $t1);

// ---------------------------------------------------------------- report
$host = function_exists('gethostname') ? gethostname() : php_uname('n');
line('SERVER STATISTICS REPORT');
kv('Generated', date('Y-m-d H:i:s T'));
kv('Hostname', $host);
kv('Run as', $cli ? 'command line (' . PHP_SAPI . ')' : 'web (' . PHP_SAPI . ')');
if (!shell_ok()) { line('Note: shell commands are disabled for this PHP, so some sections are shorter.'); }
if (ini_get('open_basedir')) { line('Note: open_basedir is set for this PHP; run from the command line for the fullest report.'); }

head('System');
$os = rd('/etc/os-release');
$pretty = ($os !== null && preg_match('/^PRETTY_NAME="?([^"\n]+)"?/m', $os, $x)) ? $x[1] : null;
kv('Operating system', $pretty ?: php_uname('s'));
kv('Kernel', php_uname('r'));
kv('Architecture', php_uname('m'));
$up = rd('/proc/uptime');
kv('Uptime', $up !== null ? dur((float)$up) : sh('uptime -p'));
$virt = sh('systemd-detect-virt');
$vendor = rd('/sys/class/dmi/id/sys_vendor');
$product = rd('/sys/class/dmi/id/product_name');
kv('Virtualization', $virt !== null && $virt !== '' ? $virt : null);
kv('Machine', trim(trim((string)$vendor) . ' ' . trim((string)$product)) ?: null);
kv('Timezone', date_default_timezone_get());

head('CPU');
$ci = rd('/proc/cpuinfo');
$model = null; $threads = 0; $mhz = []; $phys = []; $coresPer = null; $flags = '';
if ($ci !== null) {
    foreach (explode("\n", $ci) as $l) {
        if (preg_match('/^model name\s*:\s*(.+)$/', $l, $x)) { $model = trim($x[1]); }
        if (preg_match('/^processor\s*:/', $l)) { $threads++; }
        if (preg_match('/^cpu MHz\s*:\s*([\d.]+)/', $l, $x)) { $mhz[] = (float)$x[1]; }
        if (preg_match('/^physical id\s*:\s*(\d+)/', $l, $x)) { $phys[$x[1]] = true; }
        if (preg_match('/^cpu cores\s*:\s*(\d+)/', $l, $x)) { $coresPer = (int)$x[1]; }
        if ($flags === '' && preg_match('/^flags\s*:\s*(.+)$/', $l, $x)) { $flags = ' ' . $x[1] . ' '; }
    }
}
kv('Model', $model);
kv('Sockets', $phys ? count($phys) : null);
kv('Cores', $coresPer !== null ? $coresPer * max(1, count($phys)) : null);
kv('Threads (vCPUs)', $threads ?: sh('nproc'));
kv('Clock now', $mhz ? number_format(array_sum($mhz) / count($mhz), 0) . ' MHz average' : null);
$maxk = rd('/sys/devices/system/cpu/cpu0/cpufreq/cpuinfo_max_freq');
kv('Clock max', $maxk !== null ? number_format((int)$maxk / 1000, 0) . ' MHz' : null);
$feat = [];
foreach (['avx2' => 'AVX2', 'avx512f' => 'AVX-512', 'aes' => 'AES-NI', 'hypervisor' => 'running under a hypervisor'] as $f => $label) {
    if (strpos($flags, ' ' . $f . ' ') !== false) { $feat[] = $label; }
}
kv('Features', $feat ? implode(', ', $feat) : null);
$la = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
kv('Load average 1/5/15 min', $la ? implode(' / ', array_map(function ($v) { return number_format($v, 2); }, $la)) : null);
if ($c1 && $c2 && $c2[0] > $c1[0]) {
    $tot = $c2[0] - $c1[0];
    kv('CPU busy (sampled)', number_format(100 * (1 - ($c2[1] - $c1[1]) / $tot), 1) . '% over ' . CPU_SAMPLE_SECONDS . ' s');
    kv('  waiting on disk', number_format(100 * ($c2[2] - $c1[2]) / $tot, 1) . '%');
    kv('  stolen by host', number_format(100 * ($c2[3] - $c1[3]) / $tot, 1) . '% (high means a crowded VPS host)');
}

head('Memory');
$m = meminfo();
if ($m) {
    $total = $m['MemTotal'] ?? null;
    $avail = $m['MemAvailable'] ?? null;
    kv('Total', bytes($total));
    kv('In use', ($total !== null && $avail !== null) ? bytes($total - $avail) . ' (' . number_format(100 * ($total - $avail) / $total, 1) . '%)' : null);
    kv('Available', bytes($avail));
    kv('Cached / buffers', bytes(($m['Cached'] ?? 0) + ($m['Buffers'] ?? 0)));
    kv('Swap total', bytes($m['SwapTotal'] ?? null));
    kv('Swap used', isset($m['SwapTotal'], $m['SwapFree']) ? bytes($m['SwapTotal'] - $m['SwapFree']) : null);
} else {
    kv('Memory', null);
}

head('Disks and filesystems');
$mounts = rd('/proc/mounts');
$seen = [];
if ($mounts !== null) {
    line(str_pad('Mounted at', 26) . str_pad('Type', 8) . str_pad('Size', 12) . str_pad('Used', 12) . str_pad('Free', 12) . 'Use%');
    foreach (explode("\n", trim($mounts)) as $l) {
        $f = preg_split('/\s+/', $l);
        if (count($f) < 3) { continue; }
        if (!preg_match('/^(ext[234]|xfs|btrfs|zfs|f2fs|vfat|ntfs|reiserfs|jfs)$/', $f[2])) { continue; }
        if (isset($seen[$f[0]])) { continue; }
        $seen[$f[0]] = true;
        $tot = @disk_total_space($f[1]); $free = @disk_free_space($f[1]);
        if ($tot === false || $tot <= 0) {
            line(str_pad($f[1], 26) . str_pad($f[2], 8) . 'not readable from this PHP');
            continue;
        }
        line(str_pad($f[1], 26) . str_pad($f[2], 8) . str_pad(bytes($tot), 12) . str_pad(bytes($tot - $free), 12)
            . str_pad(bytes($free), 12) . number_format(100 * ($tot - $free) / $tot, 0) . '%');
    }
} else {
    kv('Filesystems', sh('df -h -x tmpfs -x devtmpfs'));
}
$blk = @scandir('/sys/block');
if (!$blk && ($ls = sh('ls /sys/block')) !== null) { $blk = preg_split('/\s+/', $ls); }
if ($blk) {
    line('');
    line(str_pad('Drive', 14) . str_pad('Size', 12) . str_pad('Kind', 8) . 'Model');
    foreach ($blk as $b) {
        if ($b === '.' || $b === '..' || preg_match('/^(loop|ram|sr|fd|dm-|zram)/', $b)) { continue; }
        $sz = rd('/sys/block/' . $b . '/size');
        $rot = rd('/sys/block/' . $b . '/queue/rotational');
        $mod = rd('/sys/block/' . $b . '/device/model');
        line(str_pad($b, 14) . str_pad($sz !== null ? bytes((int)$sz * 512) : '?', 12)
            . str_pad($rot === null ? '?' : (trim($rot) === '1' ? 'HDD' : 'SSD'), 8) . ($mod !== null ? trim($mod) : ''));
    }
    line('(Kind comes from what the VPS reports; virtual drives may say HDD on fast storage.)');
}
if ($d1 && $d2) {
    line('');
    line('Disk activity over ' . CPU_SAMPLE_SECONDS . ' s:');
    foreach ($d2 as $dev => $v) {
        if (!isset($d1[$dev])) { continue; }
        line('  ' . str_pad($dev, 12) . 'read ' . str_pad(bytes(($v[0] - $d1[$dev][0]) / $span) . '/s', 14)
            . 'write ' . str_pad(bytes(($v[1] - $d1[$dev][1]) / $span) . '/s', 14)
            . 'since boot: read ' . bytes($v[0]) . ', written ' . bytes($v[1]));
    }
}

head('Network');
if ($n2) {
    foreach ($n2 as $if => $v) {
        // A virtual interface that is down and has never carried anything is noise.
        if ($v[0] === 0 && $v[1] === 0 && trim((string)rd('/sys/class/net/' . $if . '/operstate')) === 'down') { continue; }
        $speed = rd('/sys/class/net/' . $if . '/speed');
        $state = rd('/sys/class/net/' . $if . '/operstate');
        $now = isset($n1[$if])
            ? ', now in ' . bytes(($v[0] - $n1[$if][0]) / $span) . '/s out ' . bytes(($v[1] - $n1[$if][1]) / $span) . '/s'
            : '';
        line('  ' . str_pad($if, 12) . ($state !== null ? trim($state) : '?')
            . ($speed !== null && (int)$speed > 0 ? ', link ' . (int)$speed . ' Mb/s' : '')
            . ', since boot in ' . bytes($v[0]) . ' out ' . bytes($v[1]) . $now);
    }
    line('(IP and MAC addresses are left out so this file is safe to share.)');
} else {
    kv('Interfaces', null);
}
$tcp = sh('ss -tan state established | tail -n +2 | wc -l');
kv('Open TCP connections', $tcp);

head('Software');
kv('PHP version', PHP_VERSION);
kv('PHP binary', PHP_BINARY ?: null);
kv('PHP memory_limit', ini_get('memory_limit'));
kv('PHP max_execution_time', ini_get('max_execution_time') . ' s');
kv('PHP upload_max_filesize', ini_get('upload_max_filesize'));
kv('PHP OPcache', function_exists('opcache_get_status') && @opcache_get_status(false) ? 'on' : 'off or not loaded');
kv('PHP extensions', count(get_loaded_extensions()) . ' loaded');
if (!$cli) { kv('Web server', isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : null); }
$ver = function ($cmd, $re) {
    $r = sh($cmd);
    return ($r !== null && preg_match($re, $r, $x)) ? $x[1] : null;
};
kv('Apache', $ver('apache2 -v || httpd -v', '/Apache\/([\d.]+)/'));
kv('nginx', $ver('nginx -v 2>&1', '/nginx\/([\d.]+)/'));
$db = sh('mariadb --version || mysql --version');
kv('Database client', $db !== null && $db !== '' ? preg_replace('/\s+/', ' ', $db) : null);
kv('Node.js', sh('node -v'));
kv('Processes running', ($p = sh('ps -e --no-headers | wc -l')) !== null ? $p : null);

head('Busiest processes right now');
$top = sh('ps -eo pcpu,pmem,rss,comm --sort=-pcpu --no-headers | head -n 10');
if ($top !== null && $top !== '') {
    line(str_pad('CPU%', 8) . str_pad('MEM%', 8) . str_pad('Memory', 12) . 'Program');
    foreach (explode("\n", $top) as $l) {
        $f = preg_split('/\s+/', trim($l), 4);
        if (count($f) < 4) { continue; }
        line(str_pad($f[0], 8) . str_pad($f[1], 8) . str_pad(bytes((int)$f[2] * 1024), 12) . $f[3]);
    }
} else {
    line('not available (shell commands are off for this PHP)');
}

// ---------------------------------------------------------------- write
$text = implode("\n", $out) . "\n";
$name = 'server_stats_' . date('Y-m-d_His') . '.txt';
$dir = __DIR__;
$path = $dir . DIRECTORY_SEPARATOR . $name;
if (@file_put_contents($path, $text) === false) {
    $path = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . $name;
    if (@file_put_contents($path, $text) === false) { $path = null; }
}
echo $text;
echo "\n" . ($path !== null ? 'Saved to ' . $path : 'Could not save a .txt anywhere; the report is above.') . "\n";
