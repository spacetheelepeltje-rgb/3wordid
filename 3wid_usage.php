<?php
// Admin only: usage of 3wordID and Bumperchat per day (requests, chat polls, messages sent,
// active users, PHP time), as numbers and simple inline-SVG charts. Linked at the bottom of
// the admin view of 3wid_list.php. Data: php/usage_stats.php, tables from
// sql/2026-12-04_usage_stats.sql. No IP addresses or user agents are stored.
require_once 'php/functions.php';
require_once 'login/config.php';

$data = current_user_from_session($conn);

if ($data == NULL) {
    header('Location: login/options.php?message=' . rawurlencode(t_plain('common.login_required')));
    exit;
}

$admin_id = 4;

if ((int)$data['id'] !== $admin_id) {
    header('Location: 3wid_list.php?message=' . rawurlencode(t_plain('admin.not_allowed')));
    exit;
}

$days = ((int) ($_GET['days'] ?? 30) === 90) ? 90 : 30;
$series = usage_read_series($days);
$day_list = $series['days'];

function us_e($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** Value of a metric on a day (0 when missing). */
function us_val(array $site_data, string $metric, string $day): float
{
    return (float) ($site_data[$metric][$day] ?? 0);
}

/** Sum of a metric over the period. */
function us_sum(array $site_data, string $metric, array $days): float
{
    $t = 0.0;
    foreach ($days as $d) {
        $t += us_val($site_data, $metric, $d);
    }
    return $t;
}

function us_num(float $v, int $dec = 0): string
{
    return number_format($v, $dec, '.', ',');
}

/** Ratio, or a dash when the divisor is 0. */
function us_ratio(float $a, float $b, int $dec = 1): string
{
    return $b > 0 ? us_num($a / $b, $dec) : '&ndash;';
}

/** A "nice" upper bound for the y axis (1, 2, 5 x 10^n). */
function us_nice_max(float $max): float
{
    if ($max <= 0) {
        return 1;
    }
    $exp = floor(log10($max));
    $base = pow(10, $exp);
    foreach ([1, 2, 2.5, 5, 10] as $m) {
        if ($m * $base >= $max) {
            return $m * $base;
        }
    }
    return 10 * $base;
}

/**
 * Inline SVG line + area chart of one daily series.
 * $values: list of float|null (null = no point, e.g. ratio with 0 active users).
 */
function us_chart(array $days, array $values, string $color, int $dec = 0): string
{
    $w = 640;
    $h = 190;
    $pl = 52;  // left for y labels
    $pr = 12;
    $pt = 12;
    $pb = 26;  // bottom for x labels
    $n = count($days);
    $nums = array_filter($values, fn($v) => $v !== null);
    $ymax = us_nice_max($nums ? max($nums) : 0);
    $iw = $w - $pl - $pr;
    $ih = $h - $pt - $pb;
    $x = fn($i) => $pl + ($n > 1 ? $i * $iw / ($n - 1) : $iw / 2);
    $y = fn($v) => $pt + $ih - ($v / $ymax) * $ih;

    $svg = '<svg class="chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" preserveAspectRatio="none">';
    // horizontal grid + y labels (0, half, max)
    foreach ([0, 0.5, 1] as $f) {
        $gy = $y($ymax * $f);
        $svg .= '<line x1="' . $pl . '" y1="' . round($gy, 1) . '" x2="' . ($w - $pr) . '" y2="' . round($gy, 1) . '" stroke="#eceae4"/>';
        $svg .= '<text x="' . ($pl - 8) . '" y="' . round($gy + 4, 1) . '" text-anchor="end" class="ax">' . us_e(us_num($ymax * $f, $ymax < 10 && $dec > 0 ? 1 : 0)) . '</text>';
    }
    // x labels: first, middle, last
    if ($n > 0) {
        $idx = array_unique([0, intdiv($n - 1, 2), $n - 1]);
        foreach ($idx as $i) {
            $anchor = $i === 0 ? 'start' : ($i === $n - 1 ? 'end' : 'middle');
            $label = (new DateTimeImmutable($days[$i]))->format('j M');
            $svg .= '<text x="' . round($x($i), 1) . '" y="' . ($h - 8) . '" text-anchor="' . $anchor . '" class="ax">' . us_e($label) . '</text>';
        }
    }
    // line segments (broken at nulls) and area
    $segments = [];
    $cur = [];
    foreach ($values as $i => $v) {
        if ($v === null) {
            if ($cur) { $segments[] = $cur; $cur = []; }
            continue;
        }
        $cur[] = [round($x($i), 1), round($y($v), 1)];
    }
    if ($cur) { $segments[] = $cur; }
    $base = round($pt + $ih, 1);
    foreach ($segments as $seg) {
        $pts = implode(' ', array_map(fn($p) => $p[0] . ',' . $p[1], $seg));
        if (count($seg) > 1) {
            $svg .= '<polygon points="' . $seg[0][0] . ',' . $base . ' ' . $pts . ' ' . $seg[count($seg) - 1][0] . ',' . $base . '" fill="' . $color . '" fill-opacity="0.08"/>';
            $svg .= '<polyline points="' . $pts . '" fill="none" stroke="' . $color . '" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>';
        } else {
            $svg .= '<circle cx="' . $seg[0][0] . '" cy="' . $seg[0][1] . '" r="3" fill="' . $color . '"/>';
        }
    }
    // invisible hover targets with the value per day
    foreach ($values as $i => $v) {
        $label = (new DateTimeImmutable($days[$i]))->format('D j M');
        $svg .= '<circle cx="' . round($x($i), 1) . '" cy="' . round($v === null ? $base : $y($v), 1) . '" r="7" fill="transparent"><title>'
            . us_e($label . ': ' . ($v === null ? '-' : us_num($v, $dec))) . '</title></circle>';
    }
    $svg .= '</svg>';
    return $svg;
}

$sites = [
    '3wordid'   => ['label' => '3wordID.com', 'color' => '#0f1c3f'],
    'bumperchat' => ['label' => 'Bumperchat', 'color' => '#b45309'],
];

// Page types present in the period, ordered by total over both sites
$page_types = [];
foreach ($series['sites'] as $sd) {
    foreach ($sd as $metric => $by_day) {
        if (strpos($metric, 'page:') === 0) {
            $page_types[substr($metric, 5)] = ($page_types[substr($metric, 5)] ?? 0) + array_sum($by_day);
        }
    }
}
arsort($page_types);
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo t('us.title'); ?></title>
    <link rel="icon" type="image/x-icon" href="img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <style>
      :root {
        --navy: #0f1c3f; --navy-2: #162756; --slate: #5b6478; --muted: #8a93a6;
        --line: #e6e3dc; --paper: #f7f6f3; --white: #ffffff; --gold: #b45309;
        --shadow: 0 10px 30px rgba(15, 28, 63, 0.08);
      }
      * { box-sizing: border-box; }
      html, body { margin: 0; padding: 0; }
      body { font-family: Inter, system-ui, -apple-system, Segoe UI, sans-serif; background: var(--paper); color: var(--navy); min-height: 100vh; }
      a { color: var(--navy); }
      .site-header { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 16px 28px;
        background: rgba(247,246,243,0.92); border-bottom: 1px solid var(--line); position: sticky; top: 0; z-index: 20; }
      .brand { display: flex; align-items: center; gap: 10px; text-decoration: none; color: var(--navy); font-weight: 800; letter-spacing: -0.03em; font-size: 20px; }
      .brand-mark { width: 34px; height: 34px; border-radius: 8px; overflow: hidden; background: var(--navy); }
      .header-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
      .btn { border: 0; cursor: pointer; border-radius: 10px; font-weight: 600; font-family: inherit; text-decoration: none;
        display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 10px 14px; font-size: 14px; }
      .btn-ghost { background: #fff; color: var(--navy); border: 1px solid var(--line); }
      .logout-icon { color: var(--navy); display: inline-flex; padding: 6px; }
      .wrap { max-width: 1240px; margin: 0 auto; padding: 28px 24px 64px; }
      .page-head { display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-bottom: 20px; flex-wrap: wrap; }
      h1 { margin: 0; font-size: 32px; letter-spacing: -0.04em; }
      .range { display: inline-flex; background: #fff; border: 1px solid var(--line); border-radius: 10px; overflow: hidden; }
      .range a { padding: 8px 14px; font-size: 14px; font-weight: 600; text-decoration: none; color: var(--slate); }
      .range a.on { background: var(--navy); color: #fff; }
      .flash { background: #fff; border: 1px solid #eceae4; border-left: 4px solid var(--gold); border-radius: 12px; padding: 12px 14px; margin-bottom: 18px; font-weight: 600; }
      .site { background: #fff; border: 1px solid #eceae4; border-radius: 16px; box-shadow: var(--shadow); padding: 20px; margin-bottom: 22px; }
      .site h2 { margin: 0 0 14px; font-size: 22px; letter-spacing: -0.02em; display: flex; align-items: center; gap: 10px; }
      .dot { width: 12px; height: 12px; border-radius: 50%; display: inline-block; }
      .kpis { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 18px; }
      .kpi { background: #faf9f6; border: 1px solid #f0eee8; border-radius: 12px; padding: 12px 14px; }
      .kpi span { display: block; color: var(--muted); font-size: 11px; font-weight: 600; letter-spacing: .06em; text-transform: uppercase; }
      .kpi strong { display: block; font-size: 24px; margin-top: 4px; letter-spacing: -0.02em; }
      .kpi small { display: block; color: var(--slate); font-size: 12px; margin-top: 2px; }
      .charts { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
      .chart-card h3 { margin: 0 0 6px; font-size: 14px; font-weight: 600; color: var(--slate); }
      svg.chart { width: 100%; height: auto; display: block; background: #fff; }
      svg.chart .ax { font: 11px Inter, system-ui, sans-serif; fill: #8a93a6; }
      details.pages { margin-top: 16px; }
      details.pages summary { cursor: pointer; font-weight: 600; font-size: 14px; color: var(--slate); }
      table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 14px; }
      th, td { text-align: right; padding: 8px 10px; border-top: 1px solid #f0eee8; }
      th:first-child, td:first-child { text-align: left; }
      th { color: var(--muted); font-size: 11px; letter-spacing: .06em; text-transform: uppercase; }
      .site-footer { border-top: 1px solid var(--line); padding: 18px 28px 28px; color: var(--muted); font-size: 13px; }
      @media (max-width: 800px) {
        .kpis { grid-template-columns: 1fr 1fr; }
        .charts { grid-template-columns: 1fr; }
      }
    </style>
</head>
<body>
<header class="site-header">
    <a class="brand" href="<?php echo $main_url ?? 'index.php'; ?>" title="<?php echo t('admin.to_home'); ?>">
        <span class="brand-mark"><img width="35" src="https://3WordID.com/img/3wid_big.png" alt=""></span>
        3WordID
    </a>
    <div class="header-actions">
        <?php echo lang_switcher(); ?>
        <a class="btn btn-ghost" href="3wid_list.php"><?php echo t('admin.dashboard'); ?></a>
        <a class="btn btn-ghost" href="3wid_user_list.php"><?php echo t('ue.all_users'); ?></a>
        <a href="login/logout.php" class="logout-icon" title="<?php echo t('nav.logout'); ?>">
            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-label="<?php echo t('icon.logout'); ?>">
                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path>
                <polyline points="16 17 21 12 16 7"></polyline>
                <line x1="21" y1="12" x2="9" y2="12"></line>
            </svg>
        </a>
    </div>
</header>

<main class="wrap">
    <div class="page-head">
        <h1><?php echo t('us.h1'); ?></h1>
        <div class="range">
            <a href="3wid_usage.php?days=30" class="<?php echo $days === 30 ? 'on' : ''; ?>"><?php echo t('us.days', ['n' => 30]); ?></a>
            <a href="3wid_usage.php?days=90" class="<?php echo $days === 90 ? 'on' : ''; ?>"><?php echo t('us.days', ['n' => 90]); ?></a>
        </div>
    </div>

    <?php if (!$series['ok']) { ?>
    <div class="flash"><?php echo t('us.no_tables'); ?></div>
    <?php } ?>

    <?php foreach ($sites as $site => $meta) {
        $sd = $series['sites'][$site];
        $requests = us_sum($sd, 'requests', $day_list);
        $polls = us_sum($sd, 'polls', $day_list);
        $messages = us_sum($sd, 'messages', $day_list);
        $active = us_sum($sd, 'active_users', $day_list);   // sum of daily distinct users = user-days
        $php_ms = us_sum($sd, 'php_ms', $day_list);

        $s_requests = $s_messages = $s_active = $s_ratio = [];
        foreach ($day_list as $d) {
            $r = us_val($sd, 'requests', $d);
            $a = us_val($sd, 'active_users', $d);
            $s_requests[] = $r;
            $s_messages[] = us_val($sd, 'messages', $d);
            $s_active[] = $a;
            $s_ratio[] = $a > 0 ? $r / $a : null;
        }
    ?>
    <section class="site">
        <h2><span class="dot" style="background:<?php echo $meta['color']; ?>"></span><?php echo us_e($meta['label']); ?></h2>
        <div class="kpis">
            <div class="kpi"><span><?php echo t('us.requests'); ?></span><strong><?php echo us_num($requests); ?></strong>
                <small><?php echo t('us.per_day', ['n' => us_num($requests / $days, 1)]); ?> &middot; <?php echo t('us.polls_n', ['n' => us_num($polls)]); ?></small></div>
            <div class="kpi"><span><?php echo t('us.messages'); ?></span><strong><?php echo us_num($messages); ?></strong>
                <small><?php echo t('us.per_active_day', ['n' => us_ratio($messages, $active, 2)]); ?></small></div>
            <div class="kpi"><span><?php echo t('us.active'); ?></span><strong><?php echo us_num($active); ?></strong>
                <small><?php echo t('us.avg_active', ['n' => us_num($active / $days, 1)]); ?></small></div>
            <div class="kpi"><span><?php echo t('us.req_per_user'); ?></span><strong><?php echo us_ratio($requests, $active); ?></strong>
                <small><?php echo t('us.php_avg', ['n' => us_ratio($php_ms, $requests, 0)]); ?></small></div>
        </div>
        <div class="charts">
            <div class="chart-card"><h3><?php echo t('us.chart_requests'); ?></h3><?php echo us_chart($day_list, $s_requests, $meta['color']); ?></div>
            <div class="chart-card"><h3><?php echo t('us.chart_messages'); ?></h3><?php echo us_chart($day_list, $s_messages, $meta['color']); ?></div>
            <div class="chart-card"><h3><?php echo t('us.chart_active'); ?></h3><?php echo us_chart($day_list, $s_active, $meta['color']); ?></div>
            <div class="chart-card"><h3><?php echo t('us.chart_ratio'); ?></h3><?php echo us_chart($day_list, $s_ratio, $meta['color'], 1); ?></div>
        </div>
    </section>
    <?php } ?>

    <?php if ($page_types) { ?>
    <section class="site">
        <details class="pages" open>
            <summary><?php echo t('us.page_types'); ?></summary>
            <table>
                <tr><th><?php echo t('us.page_type'); ?></th><th>3wordID.com</th><th>Bumperchat</th></tr>
                <?php foreach ($page_types as $type => $unused) { ?>
                <tr>
                    <td><?php echo us_e(str_replace('_', ' ', $type)); ?></td>
                    <td><?php echo us_num(us_sum($series['sites']['3wordid'], 'page:' . $type, $day_list)); ?></td>
                    <td><?php echo us_num(us_sum($series['sites']['bumperchat'], 'page:' . $type, $day_list)); ?></td>
                </tr>
                <?php } ?>
                <tr>
                    <td><?php echo t('us.polls'); ?></td>
                    <td><?php echo us_num(us_sum($series['sites']['3wordid'], 'polls', $day_list)); ?></td>
                    <td><?php echo us_num(us_sum($series['sites']['bumperchat'], 'polls', $day_list)); ?></td>
                </tr>
            </table>
        </details>
    </section>
    <?php } ?>
</main>

<footer class="site-footer">
    <div><?php echo $footer ?? ''; ?></div>
    <?php echo site_copyright(); ?>
</footer>
</body>
</html>
