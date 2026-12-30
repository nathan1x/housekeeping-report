<?php
// Housekeeping Report: lists leftovers and deletes nothing. Every command it runs only reads.
//   engine.php check       runs the checks and prints them as text
//   engine.php scheduled   runs the checks and sends an Unraid notification
// A check that cannot see everything reports nothing at all and says why: a half-read list would call things in use leftovers.
const HK = 'housekeeping.report';
const HK_CODE = '@VERSION@';
const HK_CONF = '/boot/config/plugins/' . HK;
const HK_LAST = '/var/run/' . HK . '/last.json';
const HK_USER_SCRIPTS = '/boot/config/plugins/user.scripts';

class HkSkip extends RuntimeException {}   // turned off or not running, so there is nothing to check
class HkFail extends RuntimeException {}   // should have worked

function hk_write(string $file, string $text): void {
    @mkdir(dirname($file), 0755, true);
    $tmp = $file . '.' . getmypid();
    if (@file_put_contents($tmp, $text) !== strlen($text) || !@rename($tmp, $file)) { @unlink($tmp); throw new HkFail("could not write $file"); }
}
function hk_json(string $file): array {
    $d = json_decode((string)@file_get_contents($file), true);
    return is_array($d) ? $d : [];
}
function hk_ini(string $file, bool $sections = false): array { return @parse_ini_file($file, $sections, INI_SCANNER_RAW) ?: []; }
function hk_cfg(): array { return hk_ini(HK_CONF . '/' . HK . '.cfg') + hk_ini(__DIR__ . '/default.cfg'); }
function hk_keep(): array { return hk_json(HK_CONF . '/keep.json'); }

function hk_run_cmd(array $cmd, int $seconds = 60): array {
    exec('timeout ' . $seconds . ' ' . implode(' ', array_map('escapeshellarg', $cmd)) . ' 2>/dev/null', $out, $rc);
    return [$rc, $out];
}
function hk_lines(array $cmd, int $seconds = 60): array {
    [$rc, $out] = hk_run_cmd($cmd, $seconds);
    if ($rc) throw new HkFail("\"$cmd[0] $cmd[1]\" " . ($rc === 124 ? 'took too long' : 'did not work'));
    return array_values(array_filter($out, fn($l) => trim($l) !== ''));
}
function hk_rows(array $cmd): array {
    return array_map(function ($l) {
        $d = json_decode($l, true);
        if (!is_array($d)) throw new HkFail('Docker gave an answer this plugin does not understand');
        return $d;
    }, hk_lines($cmd));
}
function hk_size(int $kib): string {
    foreach (['KiB', 'MiB', 'GiB', 'TiB'] as $u) { if ($kib < 1024 || $u === 'TiB') return round($kib, $kib < 10 ? 1 : 0) . " $u"; $kib /= 1024; }
}
function hk_item(string $id, string $name, string $why, string $size = '', array $more = []): array {
    return ['id' => $id, 'name' => $name, 'why' => $why, 'size' => $size] + $more;
}

// ---- what Unraid says ----
function hk_need_array(): void {
    if ((hk_ini('/var/local/emhttp/var.ini')['mdState'] ?? '') !== 'STARTED') throw new HkSkip('The array is stopped.');
}

// Every container, stopped ones too: what a stopped container uses is not a leftover
function hk_containers(): array {
    static $all = null;
    if ($all !== null) return $all;
    if ((hk_ini('/boot/config/docker.cfg')['DOCKER_ENABLED'] ?? '') !== 'yes') throw new HkSkip('Docker is turned off.');
    // a container that goes away between the two commands makes the second one fail, so try again
    for ($try = 0; $try < 3; $try++) {
        $ids = hk_lines(['docker', 'ps', '-aq', '--no-trunc']);
        if (!$ids) return $all = [];
        [$rc, $out] = hk_run_cmd(['docker', 'inspect', ...$ids]);
        $d = json_decode(implode("\n", $out), true);
        if ($rc === 0 && is_array($d) && count($d) === count($ids)) return $all = $d;
        usleep(500000);
    }
    throw new HkFail('The list of containers kept changing. Try again in a minute.');
}

// Names and sizes from Docker's own disk report; only for show, so it may fail
function hk_docker_sizes(): array {
    static $s = null;
    if ($s !== null) return $s;
    $s = ['images' => [], 'volumes' => []];
    [$rc, $out] = hk_run_cmd(['docker', 'system', 'df', '-v', '--format', '{{json .}}'], 90);
    $d = $rc ? null : json_decode(implode('', $out), true);
    foreach ($d['Images'] ?? [] as $i) $s['images'][$i['ID']] = $i['UniqueSize'];
    foreach ($d['Volumes'] ?? [] as $v) $s['volumes'][$v['Name']] = $v['Size'];
    return $s;
}

// ---- scheduled jobs ----
// The programs a cron command starts: the first word of each part, and the script given to an interpreter
function hk_programs(string $cmd): array {
    if (preg_match('#/user\.scripts/startCustom\.php\s+(/.+?)\s*(?:&?>|$)#', $cmd, $m)) return [trim($m[1], '"\'')]; // written without quotes, spaces and all
    $out = [];
    foreach (preg_split('/&&|\|\||[;|]/', preg_replace('/\d?&?>+\s*(&\d|\S+)/', ' ', $cmd)) as $part) {
        preg_match_all('/"[^"]*"|\'[^\']*\'|\S+/', ltrim($part, " \t("), $m);
        $w = array_map(fn($x) => trim($x, '"\''), $m[0]);
        while ($w && preg_match('/^(\w+=.*|nice|ionice|nohup|exec|sudo|-\S+|\d+)$/', $w[0])) array_shift($w);
        if (!$w) continue;
        $out[] = $w[0];
        if (preg_match('#(^|/)(php|bash|sh|python3?|perl)$#', $w[0]))
            foreach (array_slice($w, 1) as $a) { if ($a[0] === '-' && $a !== '-c') continue; if ($a !== '-c') $out[] = $a; break; }
    }
    // a job that tests for the file first is meant to cope without it
    return array_values(array_filter($out, fn($p) => $p !== '' && $p[0] === '/' && !preg_match('/[$*?`]/', $p) && !preg_match('#-[efxrs]\s+["\']?' . preg_quote($p, '#') . '#', $cmd)));
}
function hk_check_cron(): array {
    $tab = '/etc/cron.d/root'; $items = [];
    if (!is_readable($tab)) throw new HkFail("Could not read $tab.");
    $started = (hk_ini('/var/local/emhttp/var.ini')['mdState'] ?? '') === 'STARTED';
    $gone = fn($p) => !file_exists($p) && !(str_starts_with($p, '/mnt/') && (!$started || preg_match('#^/mnt/(disks|remotes|addons|rootshare)/#', $p)));
    foreach (file($tab, FILE_IGNORE_NEW_LINES) as $line) {
        if (!preg_match('/^\s*(@\w+|[\d*][^\s=]*(?:\s+\S+){4})\s+(.+)$/', $line, $m)) continue;
        foreach (hk_programs($m[2]) as $p) if ($gone($p)) {
            $us = str_starts_with($p, HK_USER_SCRIPTS . '/scripts/');
            $items["cron:$p"] = hk_item("cron:$p", $us ? basename(dirname($p)) : $p, ($us ? 'User script that no longer exists' : 'The program it starts does not exist') . ", still scheduled ($m[1])");
        }
    }
    // hourly, daily and so on have one shared cron entry; the scripts are named in this file
    foreach (hk_json(HK_USER_SCRIPTS . '/schedule.json') as $s) {
        $p = $s['script'] ?? ''; $f = $s['frequency'] ?? '';
        if ($p !== '' && !in_array($f, ['', 'disabled', 'custom'], true) && $gone($p)) $items["cron:$p"] ??= hk_item("cron:$p", basename(dirname($p)), "User script that no longer exists, still scheduled ($f)");
    }
    return [array_values($items), ''];
}

// ---- shares ----
function hk_check_shares(): array {
    hk_need_array();
    $live = array_map(fn($n) => strtolower(trim((string)$n, '"')), array_keys(hk_ini('/var/local/emhttp/shares.ini', true))); // section names are in quotes
    if (!$live) throw new HkFail('Unraid\'s list of shares is empty.');
    $items = [];
    foreach (glob('/boot/config/shares/*.cfg') ?: [] as $f) {
        $n = basename($f, '.cfg');
        if (in_array(strtolower($n), $live, true)) continue;
        $c = trim(hk_ini($f)['shareComment'] ?? '');
        $items[] = hk_item("share:$n", "$n.cfg", 'Settings of a share that no longer exists' . ($c !== '' ? ". Its comment was \"$c\"" : ''));
    }
    return [$items, ''];
}

// ---- Docker ----
function hk_check_networks(): array {
    $used = [];
    foreach (hk_containers() as $c) {
        $used[$c['HostConfig']['NetworkMode'] ?? ''] = 1;
        foreach ($c['NetworkSettings']['Networks'] ?? [] as $n => $x) { $used[$n] = 1; $used[$x['NetworkID'] ?? ''] = 1; }
    }
    $items = [];
    foreach (hk_rows(['docker', 'network', 'ls', '--no-trunc', '--format', '{{json .}}']) as $n) {
        $name = $n['Name'];
        // Docker's own, and the ones Unraid makes for each network port
        if (in_array($name, ['bridge', 'host', 'none', 'ingress', 'docker_gwbridge']) || preg_match('/^(br|bond|eth|wlan)\d+(\.\d+)?$/', $name)) continue;
        if (isset($used[$name]) || isset($used[$n['ID']])) continue;
        $items[] = hk_item("network:$name", $name, 'No container uses it, running or stopped' . hk_compose($n['Labels'] ?? ''));
    }
    return [$items, ''];
}
function hk_compose(string $labels): string {
    return preg_match('/com\.docker\.compose\.project=([^,]+)/', $labels, $m) ? ". Made by the Compose project \"$m[1]\"" : '';
}
function hk_check_volumes(): array {
    $used = [];
    foreach (hk_containers() as $c) foreach ($c['Mounts'] ?? [] as $m) if (($m['Type'] ?? '') === 'volume') $used[$m['Name']] = 1;
    $items = [];
    foreach (hk_rows(['docker', 'volume', 'ls', '--format', '{{json .}}']) as $v) {
        $n = $v['Name'];
        if (isset($used[$n])) continue;
        $anon = (bool)preg_match('/^[0-9a-f]{64}$/', $n);
        $items[] = hk_item("volume:$n", $n, ($anon ? 'Unnamed, left by a removed or updated container' : 'Named, and no container uses it: may hold data worth keeping') . hk_compose($v['Labels'] ?? ''), '', ['group' => $anon ? 'Unnamed volumes' : '']);
    }
    $s = $items ? hk_docker_sizes()['volumes'] : [];
    foreach ($items as $k => $i) $items[$k]['size'] = $s[$i['name']] ?? '';
    usort($items, fn($a, $b) => [$a['group'], $a['name']] <=> [$b['group'], $b['name']]);
    return [$items, ''];
}
function hk_check_images(): array {
    $used = [];
    foreach (hk_containers() as $c) $used[$c['Image']] = 1;
    $items = [];
    foreach (hk_rows(['docker', 'image', 'ls', '--no-trunc', '--format', '{{json .}}']) as $i) {
        if (isset($used[$i['ID']])) continue;
        $tag = $i['Repository'] === '<none>' ? '' : $i['Repository'] . ($i['Tag'] === '<none>' ? '' : ":$i[Tag]");
        $id = "image:$i[ID]";
        if (isset($items[$id])) { if ($tag !== '') $items[$id]['name'] .= ", $tag"; continue; }
        $items[$id] = hk_item($id, $tag !== '' ? $tag : substr($i['ID'], 7, 12) . ' (no name)', 'No container uses it, running or stopped. Created ' . substr($i['CreatedAt'], 0, 10));
    }
    $s = $items ? hk_docker_sizes()['images'] : [];
    foreach ($items as $id => $i) $items[$id]['size'] = $s[substr($id, 6)] ?? '';
    return [array_values($items), $items ? 'The size is what only that image uses; layers shared with other images stay.' : ''];
}

// ---- folders ----
// The same folder has a path through /mnt/user and one through its pool: compare what comes after /mnt/<name>/
function hk_rel(string $p): string { return trim(preg_replace('#^/mnt/[^/]+/#', '', preg_replace('#/+#', '/', $p)), '/'); }

// Where a location in Unraid's settings really is: the setting can still name a pool that was renamed or removed
function hk_place(string $base, string $what): array {
    if (is_dir($base)) return [$base, ''];
    $now = '/mnt/user/' . hk_rel($base);
    if (!is_dir($now)) throw new HkFail("Unraid's $what, $base, does not exist.");
    return [$now, "Unraid's $what is set to $base, which does not exist. Checked $now instead."];
}

// Folders right under $base, with ZFS datasets that are not mounted
function hk_children(string $base): array {
    $real = realpath($base);
    if ($real === false || !str_starts_with($real, '/mnt/')) throw new HkFail("Could not find $base.");
    $list = @scandir($real);
    if ($list === false) throw new HkFail("Could not read $base.");
    $out = [];
    foreach ($list as $n) if ($n[0] !== '.' && is_dir("$real/$n") && !is_link("$real/$n")) $out[$n] = ['path' => "$real/$n", 'dataset' => '', 'size' => ''];
    [$rc, $z] = hk_run_cmd(['zfs', 'list', '-H', '-t', 'filesystem', '-o', 'name,used,mountpoint'], 20);
    if (!$rc) foreach ($z as $l) {
        [$ds, $size, $mp] = array_pad(explode("\t", $l), 3, '');
        if (dirname($mp) === $real) $out[basename($mp)] = ['path' => $mp, 'dataset' => $ds, 'size' => $size];
    }
    ksort($out);
    return $out;
}
// Size of a plain folder, only when it is on a pool, so that no array disk has to spin up for it
function hk_du(string $path): string {
    static $until = null; $until ??= time() + 60;
    if (preg_match('#^/mnt/(user0?|disk\d+)/#', $path) || time() >= $until) return '';
    [$rc, $o] = hk_run_cmd(['du', '-skx', $path], 5);
    return $rc ? '' : hk_size((int)$o[0]);
}
function hk_folder_item(string $id, string $n, array $f, string $why): array {
    return hk_item($id, $n, $why . ($f['dataset'] !== '' ? ". ZFS dataset $f[dataset]" : ''), $f['size'] !== '' ? $f['size'] : hk_du($f['path']));
}

function hk_check_appdata(): array {
    hk_need_array();
    $containers = hk_containers();
    $cfg = hk_ini('/boot/config/docker.cfg');
    $base = rtrim($cfg['DOCKER_APP_CONFIG_PATH'] ?? '', '/');
    if ($base === '' || !str_contains(substr($base, 5), '/')) throw new HkSkip('Unraid has no default appdata location set.');
    [$base, $moved] = hk_place($base, 'default appdata location');
    $rel = hk_rel($base); $used = [];
    $under = function (string $p) use ($rel): string { $r = hk_rel($p); return str_starts_with($p, '/mnt/') && str_starts_with($r, "$rel/") ? explode('/', substr($r, strlen($rel) + 1))[0] : ''; };
    foreach ($containers as $c) foreach ($c['Mounts'] ?? [] as $m) if (($m['Type'] ?? '') === 'bind') $used[$under($m['Source'])] = 1;
    $used[$under($cfg['DOCKER_IMAGE_FILE'] ?? '')] = 1; // Docker's own folder, when it is one
    // other things that name a folder: scripts, cron, plugin settings
    $texts = [];
    foreach (array_merge(glob(HK_USER_SCRIPTS . '/scripts/*') ?: [], glob(HK_USER_SCRIPTS . '/scripts/*/script') ?: [], ['/boot/config/go', '/etc/cron.d/root'], glob('/boot/config/plugins/*/*.cfg') ?: []) as $f) {
        if (!is_file($f) || filesize($f) > 1048576 || preg_match('#/plugins/[^/]*(appdata|backup|' . preg_quote(HK) . ')[^/]*/#i', $f)) continue; // backup lists name every folder, used or not
        $texts[$f] = file_get_contents($f);
    }
    $templates = [];
    foreach (glob('/boot/config/plugins/dockerMan/templates-user/*.xml') ?: [] as $f) {
        $x = @simplexml_load_file($f);
        if ($x) foreach ($x->Config as $c) if ((string)$c['Type'] === 'Path' && ($n = $under(trim((string)$c))) !== '') $templates[$n] ??= basename($f);
    }
    // a plugin can keep its data in an appdata folder with its own name
    $plugins = array_map(fn($f) => strtolower(basename($f, '.plg')), glob('/boot/config/plugins/*.plg') ?: []);
    $items = []; $named = [];
    foreach (hk_children($base) as $n => $f) {
        $n = (string)$n;
        if (isset($used[$n])) continue;
        if (in_array(strtolower($n), $plugins, true)) { $named[] = "$n (installed plugin of that name)"; continue; }
        foreach ($texts as $file => $t)
            if (preg_match('#/mnt/[^/\s]+/' . preg_quote("$rel/$n", '#') . '(?![\w.-])#', $t)) { $named[] = "$n (" . (basename($file) === 'script' ? 'user script ' . basename(dirname($file)) : basename($file)) . ')'; continue 2; }
        $items[] = hk_folder_item("appdata:$n", $n, $f, 'No container uses it' . (isset($templates[$n]) ? ". Belonged to the removed container of template $templates[$n]" : ''));
    }
    return [$items, trim($moved . ($named ? ' Left out, because something other than a container seems to use them: ' . implode(', ', $named) . '.' : ''))];
}

function hk_check_vms(): array {
    hk_need_array();
    $cfg = hk_ini('/boot/config/domain.cfg');
    if (($cfg['SERVICE'] ?? '') !== 'enable') throw new HkSkip('Virtual machines are turned off.');
    $base = rtrim($cfg['DOMAINDIR'] ?? '', '/');
    if ($base === '' || !str_contains(substr($base, 5), '/')) throw new HkSkip('Unraid has no VM storage location set.');
    [$base, $moved] = hk_place($base, 'default VM storage path');
    $rel = hk_rel($base); $used = [];
    foreach (hk_lines(['virsh', 'list', '--all', '--name'], 20) as $vm) {
        $used[strtolower($vm)] = 1;
        $xml = implode("\n", hk_lines(['virsh', 'dumpxml', $vm], 20));
        preg_match_all('#[\'">](/mnt/[^\'"<]+)#', $xml, $m);
        foreach ($m[1] as $p) { $r = hk_rel(html_entity_decode($p, ENT_QUOTES | ENT_XML1)); if (str_starts_with($r, "$rel/")) $used[strtolower(explode('/', substr($r, strlen($rel) + 1))[0])] = 1; }
    }
    $items = [];
    foreach (hk_children($base) as $n => $f) if (!isset($used[strtolower((string)$n)])) $items[] = hk_folder_item("vm:$n", (string)$n, $f, 'No VM has this name or a disk in it');
    return [$items, $moved . ($moved !== '' ? ' It can be corrected in Settings > VM Manager.' : '')];
}

// ---- report ----
function hk_sections(): array {
    return [
        'cron' => ['Scheduled jobs', 'job', 'hk_check_cron', 'For a user script, open Settings > User Scripts and press Apply: that writes the schedule again without scripts that are gone.'],
        'shares' => ['Share settings', 'share setting', 'hk_check_shares', 'The Clean Up button on the Shares tab removes all of them at once.'],
        'networks' => ['Docker networks', 'network', 'hk_check_networks', 'To remove one, in the Unraid terminal: docker network rm NAME'],
        'volumes' => ['Docker volumes', 'volume', 'hk_check_volumes', 'In the Unraid terminal, "docker volume prune" deletes every unused unnamed volume, and "docker volume rm NAME" deletes one. Neither can be undone.'],
        'images' => ['Docker images', 'image', 'hk_check_images', 'On the Docker tab, turn on Advanced View. They are at the bottom as "orphan image": click the icon, then Remove.'],
        'appdata' => ['Appdata folders', 'appdata folder', 'hk_check_appdata', 'Look inside before you delete one: it may hold the only copy of an app\'s settings. The Appdata Cleanup Plus plugin can remove them.'],
        'vms' => ['VM folders', 'VM folder', 'hk_check_vms', 'Look inside before you delete one. A ZFS dataset is not removed like a folder: use "zfs destroy" with its name, which cannot be undone.'],
    ];
}
function hk_check(): array {
    $r = ['time' => time(), 'sections' => []];
    foreach (hk_sections() as $k => [, , $fn]) {
        try { [$items, $note] = $fn(); $r['sections'][$k] = ['state' => 'ok', 'note' => $note, 'items' => $items]; }
        catch (HkSkip $e) { $r['sections'][$k] = ['state' => 'skipped', 'note' => $e->getMessage(), 'items' => []]; }
        catch (Throwable $e) { $r['sections'][$k] = ['state' => 'failed', 'note' => $e->getMessage(), 'items' => []]; }
    }
    hk_write(HK_LAST, json_encode($r, JSON_INVALID_UTF8_SUBSTITUTE));
    return $r;
}
// [leftovers per section without the kept ones, sections that failed]
function hk_open(array $r, array $keep): array {
    $open = $bad = [];
    foreach (hk_sections() as $k => $s) {
        if (($r['sections'][$k]['state'] ?? '') === 'failed') $bad[] = $s[0];
        $i = array_values(array_filter($r['sections'][$k]['items'] ?? [], fn($i) => !in_array($i['id'], $keep, true)));
        if ($i) $open[$k] = $i;
    }
    return [$open, $bad];
}
function hk_count(int $n, string $what): string { return "$n $what" . ($n === 1 ? '' : 's'); }
function hk_total(array $open): int { return array_sum(array_map('count', $open)); }
function hk_summary(array $open): string {
    $p = [];
    foreach (hk_sections() as $k => $s) if (isset($open[$k])) $p[] = hk_count(count($open[$k]), $s[1]);
    return implode(', ', $p);
}
function hk_scheduled(): void {
    $r = hk_check();
    [$open, $bad] = hk_open($r, hk_keep());
    $ids = array_column(array_merge(...array_values($open) ?: [[]]), 'id');
    $file = HK_CONF . '/seen.json';
    $seen = hk_json($file);
    $new = count(array_diff($ids, $seen));
    // what a skipped or failed check would have found is still known, not new next time
    $blind = array_keys(array_filter($r['sections'], fn($s) => $s['state'] !== 'ok'));
    $prefix = ['cron' => 'cron', 'shares' => 'share', 'networks' => 'network', 'volumes' => 'volume', 'images' => 'image', 'appdata' => 'appdata', 'vms' => 'vm'];
    foreach ($seen as $id) foreach ($blind as $k) if (str_starts_with($id, "$prefix[$k]:")) $ids[] = $id;
    sort($ids);
    if ($ids !== $seen) hk_write($file, json_encode($ids));
    if (hk_cfg()['NOTIFY'] === 'new' && !$new && !$bad) return;
    $n = hk_total($open);
    $text = $n ? hk_summary($open) . ($new ? ". $new new since the last scheduled check." : '. Nothing new.') : 'No leftovers in what was checked.';
    if ($bad) $text .= ' Could not check: ' . implode(', ', $bad) . '.';
    hk_run_cmd(['/usr/local/emhttp/webGui/scripts/notify', '-e', 'Housekeeping Report', '-s', 'Housekeeping: ' . ($n ? hk_count($n, 'leftover') . ' found' : ($bad ? 'check incomplete' : 'nothing left over')),
        '-d', $text, '-i', $bad ? 'warning' : 'normal', '-l', '/Settings/HousekeepingReport'], 60);
}

// ---- settings ----
function hk_cron_line(array $c): string {
    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $c['TIME'], $t)) throw new HkFail('The time has to look like 10:20.');
    $day = preg_match('/^[0-6]$/', $c['DAY']) ? $c['DAY'] : '6';
    $when = ['daily' => '* * *', 'weekly' => "* * $day", 'monthly' => '1 * *'][$c['SCHEDULE']] ?? null;
    return $when === null ? '' : "# Housekeeping Report\n" . (int)$t[2] . ' ' . (int)$t[1] . " $when /usr/bin/php " . __DIR__ . "/engine.php scheduled >/dev/null 2>&1\n\n";
}
function hk_save(array $post): void {
    $c = [];
    foreach (hk_cfg() as $k => $v) $c[$k] = preg_replace('/[^\w:]/', '', (string)($post[$k] ?? $v));
    $cron = hk_cron_line($c);
    $text = '';
    foreach ($c as $k => $v) $text .= "$k=\"$v\"\n";
    hk_write(HK_CONF . '/' . HK . '.cfg', $text);
    $f = HK_CONF . '/' . HK . '.cron';
    if ($cron !== '') hk_write($f, $cron); elseif (file_exists($f)) unlink($f);
    hk_run_cmd(['/usr/local/sbin/update_cron']);
}
function hk_set_keep(string $id, bool $on): void {
    $keep = array_values(array_diff(hk_keep(), [$id]));
    if ($on) {
        if (!in_array($id, array_merge(...array_values(array_map(fn($s) => array_column($s['items'], 'id'), hk_json(HK_LAST)['sections'] ?? [])) ?: [[]]), true)) throw new HkFail('That is no longer in the report. Check again.');
        $keep[] = $id;
    }
    hk_write(HK_CONF . '/keep.json', json_encode($keep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

// ---- output ----
function hk_text(array $r): string {
    [$open, $bad] = hk_open($r, hk_keep());
    $o = 'Housekeeping Report ' . HK_CODE . ', ' . date('Y-m-d H:i', $r['time']) . "\n" . hk_count(hk_total($open), 'leftover') . "\n";
    foreach (hk_sections() as $k => $s) {
        $x = $r['sections'][$k];
        $o .= "\n$s[0]: " . ($x['state'] === 'ok' ? count($open[$k] ?? []) : ($x['state'] === 'failed' ? 'COULD NOT CHECK' : 'not checked')) . ($x['note'] !== '' ? ". $x[note]" : '') . "\n";
        foreach ($open[$k] ?? [] as $i) $o .= "  $i[name]" . ($i['size'] !== '' ? " [$i[size]]" : '') . ": $i[why]\n";
    }
    return $o;
}
function hk_html(array $r): string {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE);
    if (empty($r['sections'])) return '<p>No report yet. Press Check now.</p>';
    $keep = hk_keep(); [$open] = hk_open($r, $keep); $n = hk_total($open);
    $o = '<p class="hk-sum"><b>' . ($n ? hk_count($n, 'leftover') . ' found' : 'Nothing left over') . '</b>' . ($n ? ': ' . $h(hk_summary($open)) : '') . '. Checked ' . date('M j, Y, g:i A', $r['time']) . '.</p>';
    $row = fn($i, $kept) => '<tr><td class="hk-name">' . $h($i['name']) . '</td><td>' . $h($i['why']) . '</td><td class="hk-size">' . $h($i['size']) . '</td><td class="hk-act"><a href="#" class="hk-keep" data-op="' . ($kept ? 'unkeep' : 'keep') . '" data-id="' . $h($i['id']) . '">' . ($kept ? 'List again' : 'Keep') . '</a></td></tr>';
    $table = fn($rows) => "<table class='hk-table'><thead><tr><td>Name</td><td>Why it is listed</td><td>Size</td><td></td></tr></thead><tbody>$rows</tbody></table>";
    $kept = '';
    foreach (hk_sections() as $k => $s) {
        $x = $r['sections'][$k] ?? ['state' => 'skipped', 'note' => '', 'items' => []];
        $c = count($open[$k] ?? []);
        $o .= '<div class="title"><span class="left">' . $h($s[0]) . ': ' . ($x['state'] === 'ok' ? ($c ?: 'none') : ($x['state'] === 'failed' ? '<span class="orange-text">could not check</span>' : 'not checked')) . '</span></div>';
        $plain = ''; $groups = [];
        foreach ($x['items'] as $i) {
            if (in_array($i['id'], $keep, true)) { $kept .= $row($i, true); continue; }
            if (($i['group'] ?? '') !== '') $groups[$i['group']][] = $row($i, false); else $plain .= $row($i, false);
        }
        if ($plain !== '') $o .= $table($plain);
        foreach ($groups as $g => $rows) $o .= '<details><summary>' . $h($g) . ': ' . count($rows) . '</summary>' . $table(implode('', $rows)) . '</details>';
        if ($c) $o .= '<p class="hk-help">' . $h($s[3]) . '</p>';
        if ($x['note'] !== '') $o .= '<p class="hk-help">' . $h($x['note']) . '</p>';
    }
    return $o . ($kept !== '' ? '<div class="title"><span class="left">Kept on purpose</span></div>' . $table($kept) . '<p class="hk-help">These are not counted.</p>' : '');
}

if (PHP_SAPI === 'cli' && realpath($argv[0] ?? '') === __FILE__) {
    try {
        switch ($argv[1] ?? '') {
            case 'check': echo hk_text(hk_check()); break;
            case 'scheduled': hk_scheduled(); break;
            default: fwrite(STDERR, "usage: engine.php check|scheduled\n"); exit(2);
        }
    } catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
}
