<?php
/*
    install.sh pdf's PHP part: php tc-lib-pdf.php fetch <folder> [<version>]
    downloads tc-lib-pdf (the version, else its newest release tag) and its tecnickcom/* dependencies (their composer.json, followed), each at the newest tag its constraint
    allows, into <folder>/<package>; writes autoload.php (the packages' PSR-4 namespaces, K_PATH_FONTS, K_PATH_CACHE: the app requires only this file), VERSIONS, and the
    font sources (.font-mirror: tc-font-mirror's newest tag)
*/
const OWNER = 'tecnickcom';

function fail($msg) { fwrite(STDERR, "error: $msg\n"); exit(1); }

function http($url) {
    $c = curl_init($url);
    curl_setopt_array($c, [ CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_HTTPHEADER => [ 'User-Agent: qflows-installer' ], CURLOPT_TIMEOUT => 600 ]);
    $body = curl_exec($c);
    $code = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    if ($body === false || $code !== 200)
        fail("GET $url: " . ($body === false ? curl_error($c) : "HTTP $code"));
    return $body;
}

//the release tags (x.y.z) of a repository, newest first (git ls-remote: GitHub's API would limit the requests)
function tags($repo) {
    exec('git ls-remote --tags --refs ' . escapeshellarg('https://github.com/' . OWNER . "/$repo.git") . ' 2>&1', $lines, $rc);
    if ($rc !== 0)
        fail("$repo: git ls-remote failed: " . implode(' ', $lines));
    $out = [];
    foreach ($lines as $l) {
        if (preg_match('~refs/tags/(v?\d+\.\d+\.\d+)$~', $l, $m))
            $out[] = $m[1];
    }
    usort($out, fn($a, $b) => version_compare(ltrim($b, 'v'), ltrim($a, 'v')));
    return $out ?: fail("$repo: no release tags");
}

//whether version $v satisfies Composer constraint $c (^x.y[.z], ~x.y, >=x.y, x.y.z, *, alternatives with ||)
function satisfies($v, $c) {
    $v = ltrim($v, 'v');
    foreach (preg_split('/\s*\|\|?\s*/', trim($c)) as $alt) {
        if ($alt === '*' || $alt === '')
            return true;
        if (preg_match('/^\^(\d+)(?:\.(\d+))?(?:\.(\d+))?$/', $alt, $m)) {
            $min = $m[1] . '.' . ($m[2] ?? 0) . '.' . ($m[3] ?? 0);
            $max = (int)$m[1] > 0 ? ((int)$m[1] + 1) . '.0.0' : '0.' . ((int)($m[2] ?? 0) + 1) . '.0';
            if (version_compare($v, $min, '>=') && version_compare($v, $max, '<'))
                return true;
        } elseif (preg_match('/^~(\d+)\.(\d+)(?:\.(\d+))?$/', $alt, $m)) {
            $min = "$m[1].$m[2]." . ($m[3] ?? 0);
            $max = isset($m[3]) ? "$m[1]." . ((int)$m[2] + 1) . '.0' : ((int)$m[1] + 1) . '.0.0';
            if (version_compare($v, $min, '>=') && version_compare($v, $max, '<'))
                return true;
        } elseif (preg_match('/^>=\s*(\d+(?:\.\d+){0,2})$/', $alt, $m)) {
            if (version_compare($v, $m[1], '>='))
                return true;
        } elseif (preg_match('/^v?(\d+\.\d+\.\d+)$/', $alt, $m)) {
            if (version_compare($v, $m[1], '=='))
                return true;
        } else {
            fail("constraint `$c`: not understood");
        }
    }
    return false;
}

function extract_to($tgz, $dir) {
    @mkdir($dir, 0755, true);
    exec('tar xzf ' . escapeshellarg($tgz) . ' -C ' . escapeshellarg($dir) . ' --strip-components=1', $o, $rc);
    if ($rc !== 0)
        fail("can't extract $tgz");
}

function download($repo, $tag, $dir) {
    $tgz = tempnam(sys_get_temp_dir(), 'tclib');
    file_put_contents($tgz, http('https://codeload.github.com/' . OWNER . "/$repo/tar.gz/refs/tags/$tag"));
    extract_to($tgz, $dir);
    unlink($tgz);
}

[ , $cmd ] = $argv + [ 1 => '' ];

if ($cmd === 'fetch') {
    [ , , $root, $version ] = $argv + [ 2 => '', 3 => '' ];
    if ($version === '')
        $version = tags('tc-lib-pdf')[0];
    //packages to install => their constraint (first seen); resolved => tag
    $queue = [ 'tc-lib-pdf' => $version ];
    $resolved = [];
    $psr4 = [];
    while ($queue) {
        $repo = array_key_first($queue);
        $want = array_shift($queue);
        if ($repo === 'tc-lib-pdf') {
            $tag = $want;
        } else {
            $tag = null;
            foreach (tags($repo) as $t) {
                if (satisfies($t, $want)) {
                    $tag = $t;
                    break;
                }
            }
            if ($tag === null)
                fail("$repo: no tag satisfies $want");
        }
        echo "  $repo $tag\n";
        download($repo, $tag, "$root/$repo");
        $resolved[$repo] = $tag;
        $composer = json_decode((string)@file_get_contents("$root/$repo/composer.json"), true) ?: fail("$repo: no composer.json");
        foreach ($composer['autoload']['psr-4'] ?? [] as $ns => $path)
            $psr4[$ns] = "$repo/" . trim((string)$path, '/');
        foreach ($composer['require'] ?? [] as $pkg => $constraint) {
            if (!str_contains($pkg, '/'))
                continue;
            [ $vendor, $name ] = explode('/', $pkg, 2);
            if ($vendor !== OWNER)
                fail("$repo requires $pkg: only " . OWNER . '/* packages are installed by this script');
            if (!isset($resolved[$name]) && !isset($queue[$name]))
                $queue[$name] = $constraint;
        }
    }

    //the longest namespace first: Com\Tecnick\Pdf\Font\ before Com\Tecnick\Pdf\; a class not found there is looked for in the shorter ones too
    //(tc-lib-unicode has classes of Com\Tecnick\Unicode\Data\, tc-lib-unicode-data's namespace)
    uksort($psr4, fn($a, $b) => strlen($b) <=> strlen($a));
    $map = var_export($psr4, true);
    $list = implode(', ', array_map(fn($r, $t) => "$r $t", array_keys($resolved), $resolved));
    file_put_contents("$root/autoload.php", <<<PHPCODE
<?php
//written by install.sh pdf (setup/tc-lib-pdf.php): $list
if (!defined('K_PATH_FONTS'))
    define('K_PATH_FONTS', __DIR__ . '/fonts/');
//its temporary files where the app keeps its own (tc-lib-file would take php.ini's upload_tmp_dir first)
if (!defined('K_PATH_CACHE'))
    define('K_PATH_CACHE', rtrim(sys_get_temp_dir(), '/') . '/');
spl_autoload_register(static function (\$class) {
    static \$map = $map;
    foreach (\$map as \$ns => \$dir) {
        if (strncmp(\$class, \$ns, strlen(\$ns)) === 0) {
            \$file = __DIR__ . '/' . \$dir . '/' . str_replace('\\\\', '/', substr(\$class, strlen(\$ns))) . '.php';
            if (is_file(\$file)) {
                require \$file;
                return;
            }
        }
    }
});

PHPCODE);
    $versions = '';
    foreach ($resolved as $r => $t)
        $versions .= "$r $t\n";
    file_put_contents("$root/VERSIONS", $versions);

    //the font sources: the newest tag of tc-font-mirror
    $mirror = tags('tc-font-mirror')[0];
    echo "  tc-font-mirror $mirror (fonts)\n";
    download('tc-font-mirror', $mirror, "$root/.font-mirror");
    file_put_contents("$root/VERSIONS", "tc-font-mirror $mirror\n", FILE_APPEND);
    exit(0);
}

fail("unknown command $cmd");
