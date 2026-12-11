<?php
// Bumperchat login in two steps.
//   Step 1: the identifier (email, 3WordID or licence plate).
//   Step 2: the password field, or the Google button when that account signs in with Google
//           (see bumperchat_identifier_login_method()). No explanatory text on either step.
// A remembered identifier (BCIDENT cookie) skips step 1.
// After login, return to the claim flow or to chat. Optional "stay logged in" (30 days).

require_once __DIR__ . '/../php/functions.php';
require_once __DIR__ . '/../login/config.php';
require_once __DIR__ . '/../php/email_auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');

$next = bumperchat_safe_next((string) ($_POST['next'] ?? $_GET['next'] ?? ''), '');
if ($next === 'index.php') {
    // Homepage sign-in should open the chat inbox, not return to the landing page.
    $next = 'list_messages.php';
}
// The page the visitor really asked for. The fallback below (leftover claim state) is not a
// request: a 3wordID account then lands on its 3wordID list (bumperchat_after_login_redirect).
$next_req = $next === 'login.php' ? '' : $next;
if ($next === '' || $next === 'login.php') {
    $state = bumperchat_claim_state();
    $next = bumperchat_normalize_words((string) ($state['words'] ?? '')) !== ''
        ? 'claim_register.php'
        : ((string) ($state['country'] ?? '') !== '' ? 'claim.php' : 'list_messages.php');
}

$user = current_user_from_session($conn);
if ($user) {
    bumperchat_after_login_redirect($user, $next, false, $next_req);
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
if (bumperchat_ident_forget_requested()) {
    unset($_SESSION['bc_login_step']);
}
bumperchat_ident_handle_forget();

function bc_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

function bc_login_self(string $next, array $extra = []): string
{
    $qs = [];
    if ($next !== '' && $next !== 'list_messages.php') {
        $qs['next'] = $next;
    }
    $qs += $extra;
    return 'login.php' . ($qs ? '?' . http_build_query($qs) : '');
}

$error = '';
// Message from the Google return (login/welcome.php): only known lang keys
$err_get = (string) ($_GET['err'] ?? '');
if (in_array($err_get, ['welcome.expired', 'welcome.failed', 'welcome.spam'], true)) {
    $error = $err_get;
}
$remember_value = false;
$remember_ident = true;

// "Change" on step 2: back to the identifier step.
if (isset($_GET['change'])) {
    unset($_SESSION['bc_login_step']);
    $_SESSION['bc_login_pick'] = 1; // do not jump to step 2 from the BCIDENT cookie this time
    header('Location: ' . bc_login_self($next_req), true, 303);
    exit;
}
$pick_identifier = !empty($_SESSION['bc_login_pick']);
unset($_SESSION['bc_login_pick']);

// A plate typed in the start-page search box and "Log in" clicked there (?plate=...):
// that plate is the identifier, so its sign-in method is shown straight away.
$plate_param = bumperchat_ident_clean((string) ($_GET['plate'] ?? ''));
if (isset($_GET['both']) && $plate_param === '') {
    unset($_SESSION['bc_login_step']);
}
$plate_country = strtoupper(trim((string) ($_GET['country'] ?? '')));
if ($plate_param !== '' && $_SERVER['REQUEST_METHOD'] !== 'POST' && !isset($_GET['change'])) {
    // A plate nobody registered yet: create the account for it (claim_register.php shows the plate).
    $free = bumperchat_chat_target($plate_param, $plate_country);
    if ($free['ok'] && $free['plate'] !== '' && db_3wordid_exists_status($free['words']) === null) {
        // Same three parts in the visitor's own country (default of the plate pages): show it that way
        $home = bumperchat_country($plate_country !== '' ? $plate_country : bumperchat_remembered_country());
        if ($home && empty($home['regions'])) {
            $home_plate = bumperchat_format_plate($home, $plate_param, '');
            if (bumperchat_plate_to_words($home, $home_plate, '') === $free['words']) {
                $free = ['country' => $home['code'], 'region' => '', 'plate' => $home_plate] + $free;
            }
        }
        $free_c = $free['country'] !== '' ? bumperchat_country($free['country']) : null;
        if ($free_c && bumperchat_plate_to_words($free_c, $free['plate'], $free['region']) === $free['words']) {
            bumperchat_claim_state_set([
                'country' => $free['country'],
                'region'  => $free['region'],
                'plate'   => $free['plate'],
                'words'   => $free['words'],
            ]);
            header('Location: claim_register.php', true, 303);
            exit;
        }
    }
    $step = [
        'identifier' => $plate_param,
        'country'    => $plate_country,
        'method'     => bumperchat_identifier_login_method($conn, $plate_param, $plate_country),
        'from_plate' => 1,
    ];
    $_SESSION['bc_login_step'] = $step;
}
// No plate and no identifier chosen yet: one screen with both methods (identifier + password,
// and a button for each external provider, Google now; Apple / Facebook later).
$both = false;

$step = is_array($_SESSION['bc_login_step'] ?? null) ? $_SESSION['bc_login_step'] : null;
$id_value = $step ? (string) ($step['identifier'] ?? '') : bumperchat_ident_cookie_read();
$country_value = $step ? (string) ($step['country'] ?? '') : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do = (string) ($_POST['do'] ?? '');
    if (!bumperchat_csrf_ok()) {
        $error = 'common.session_expired';
    } elseif ($do === 'identifier') {
        $id_value = bumperchat_ident_clean((string) ($_POST['identifier'] ?? ''));
        $country_value = strtoupper(trim((string) ($_POST['country'] ?? '')));
        $remember_ident = !empty($_POST['remember_identifier']);
        if ($id_value !== '') {
            if ($remember_ident) {
                bumperchat_ident_cookie_save($id_value);
            } elseif (isset($_POST['remember_identifier'])) {
                bumperchat_ident_cookie_clear();
            }
            $step = [
                'identifier' => $id_value,
                'country'    => $country_value,
                'method'     => bumperchat_identifier_login_method($conn, $id_value, $country_value),
            ];
            $_SESSION['bc_login_step'] = $step;
        }
    } elseif ($do === 'both') {
        // One screen with both methods: identifier + password together
        $id_value = bumperchat_ident_clean((string) ($_POST['identifier'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $remember_value = !empty($_POST['remember_me']);
        $result = email_auth_login($conn, $id_value, $password, '');
        if ($result['user_id'] > 0) {
            $plain_email = (string) ($result['email'] ?? '');
            establish_user_session($conn, $result['user_id'], $plain_email !== '' ? $plain_email : null);
            bumperchat_mark_session('');
            if ($remember_value) {
                remember_issue($conn, $result['user_id'], 'bumperchat');
            }
            unset($_SESSION['bc_login_step']);
            $user = current_user_from_session($conn);
            if ($user) {
                bumperchat_after_login_redirect($user, $next, false, $next_req);
            }
        }
        $error = $result['error'];
        $step = null;
        unset($_SESSION['bc_login_step']);
    } elseif ($do === 'password' && $step) {
        $password = (string) ($_POST['password'] ?? '');
        $remember_value = !empty($_POST['remember_me']);
        $result = email_auth_login($conn, (string) $step['identifier'], $password, (string) ($step['country'] ?? ''));
        if ($result['user_id'] > 0) {
            $plain_email = (string) ($result['email'] ?? '');
            establish_user_session($conn, $result['user_id'], $plain_email !== '' ? $plain_email : null);
            $words = bumperchat_normalize_words((string) (bumperchat_claim_state()['words'] ?? ''));
            bumperchat_mark_session($words);
            if ($remember_value) {
                remember_issue($conn, $result['user_id'], 'bumperchat');
            }
            unset($_SESSION['bc_login_step']);
            $user = current_user_from_session($conn);
            if ($user) {
                bumperchat_after_login_redirect($user, $next, false, $next_req);
            }
        }
        $error = $result['error'];
    }
}
// No plate and no identifier step in progress: both methods on one screen. A remembered
// identifier (BCIDENT cookie) is only prefilled.
$both = !$step;

$on_step2 = is_array($step) && (string) ($step['identifier'] ?? '') !== '';
$method = $on_step2 ? (string) ($step['method'] ?? 'password') : 'password';
$providers = bumperchat_external_login_providers($next_req);
$provider = ($method !== 'password' && isset($providers[$method])) ? $providers[$method] : null;
$id_value = $on_step2 ? (string) $step['identifier'] : $id_value;
$change_href = bc_login_self($next_req, ['change' => 1]);
// Plate already entered on the start page (?plate=): show it as a licence plate (number-plate look).
$step_plate_face = '';
if ($on_step2 && !empty($step['from_plate'])) {
    $face_t = bumperchat_chat_target($id_value, $country_value);
    $face_code = $country_value !== '' ? $country_value : (string) ($face_t['country'] ?? '');
    if ($face_code === '') {
        $face_code = bumperchat_remembered_country();
    }
    $face_c = bumperchat_country($face_code);
    if ($face_c && empty($face_c['regions'])) {
        $step_plate_face = bumperchat_plate_face_html($face_c, [
            'value' => $id_value,
            'readonly' => true,
        ]);
    }
}
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <?php echo $google_stats; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo t('bc.login_title'); ?></title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <link rel="stylesheet" href="../css/newstyle.css">
    <link rel="stylesheet" href="../css/bumperchat.css?v=14">
</head>
<body class="bc-body">
    <?php echo bumperchat_header($user); ?>

    <main class="bc-wrap bc-wrap-narrow">
        <?php if ($error !== ''): ?>
            <div class="bc-flash" role="alert"><?php echo t($error); ?></div>
        <?php endif; ?>

        <?php if ($both): ?>
        <?php
        // No plate entered yet: ask for the licence plate (number-plate look, country from IP / NL) and the password.
        $plate_face_country = bumperchat_country(bumperchat_remembered_country()) ?: bumperchat_country('NL');
        $plate_face_value = strpos($id_value, '@') === false ? $id_value : '';
        ?>
        <form class="bc-card" method="post" action="<?php echo bc_e(bc_login_self($next_req)); ?>" autocomplete="on">
            <label class="bc-label" for="bcPlate"><?php echo t('bc.plate'); ?></label>
            <div class="bc-plate-row"><?php echo bumperchat_plate_face_html($plate_face_country ?: ['code' => 'NL', 'strip' => 'NL', 'examples' => [['plate' => 'AB-123-C']]], [
                'name' => 'identifier', // name="identifier"
                'value' => $plate_face_value,
            ]); ?></div>
            <label class="bc-label" for="login_password"><?php echo t('login.password'); ?></label>
            <input id="login_password" name="password" class="bc-input" type="password" required autocomplete="current-password">
            <input type="hidden" name="do" value="both">
            <input type="hidden" name="next" value="<?php echo bc_e($next_req); ?>">
            <?php echo bumperchat_csrf_field(); ?>
            <button class="btn btn-primary bc-full" type="submit"><?php echo t('elogin.submit'); ?></button>
        </form>
        <?php foreach ($providers as $prov): ?>
        <a class="btn bc-google bc-full bc-login-provider" href="<?php echo bc_e($prov['url']); ?>">
            <?php echo $prov['icon']; ?><span><?php echo t($prov['label']); ?></span>
        </a>
        <?php endforeach; ?>
        <p class="bc-back"><a href="forgot.php"><?php echo t('reset.forgot_link'); ?></a> · <a href="register.php"><?php echo t('reg.submit'); ?></a></p>

        <?php elseif ($provider !== null): ?>
        <div class="bc-card bc-google-card">
            <?php if ($step_plate_face !== ''): ?><div class="bc-plate-row"><?php echo $step_plate_face; ?></div><?php endif; ?>
            <p class="bc-login-ident"><span><?php echo $step_plate_face !== '' ? '' : bc_e($id_value); ?></span> <a href="<?php echo bc_e($change_href); ?>"><?php echo t('bc.login_change'); ?></a></p>
            <a class="btn bc-google bc-full" href="<?php echo bc_e($provider['url']); ?>">
                <?php echo $provider['icon']; ?><span><?php echo t($provider['label']); ?></span>
            </a>
        </div>
        <p class="bc-back"><a href="register.php"><?php echo t('reg.submit'); ?></a></p>

        <?php else: ?>
        <form class="bc-card" method="post" action="<?php echo bc_e(bc_login_self($next_req)); ?>" autocomplete="on">
            <?php if ($step_plate_face !== ''): ?><div class="bc-plate-row"><?php echo $step_plate_face; ?></div><?php endif; ?>
            <p class="bc-login-ident"><span><?php echo $step_plate_face !== '' ? '' : bc_e($id_value); ?></span> <a href="<?php echo bc_e($change_href); ?>"><?php echo t('bc.login_change'); ?></a></p>
            <input type="text" name="username" autocomplete="username" value="<?php echo bc_e($id_value); ?>" hidden>
            <label class="bc-label" for="login_password"><?php echo t('login.password'); ?></label>
            <input id="login_password" name="password" class="bc-input" type="password" required autocomplete="current-password" autofocus>
            <label class="bc-check-row">
                <input type="checkbox" name="remember_me" value="1"<?php echo $remember_value ? ' checked' : ''; ?>>
                <span><?php echo t('login.remember'); ?></span>
            </label>
            <input type="hidden" name="do" value="password">
            <input type="hidden" name="next" value="<?php echo bc_e($next_req); ?>">
            <?php echo bumperchat_csrf_field(); ?>
            <button class="btn btn-primary bc-full" type="submit"><?php echo t('elogin.submit'); ?></button>
        </form>
        <p class="bc-back"><a href="forgot.php"><?php echo t('reset.forgot_link'); ?></a> · <a href="register.php"><?php echo t('reg.submit'); ?></a></p>
        <?php endif; ?>
    </main>

    <footer class="site-footer">
        <span><?php echo bumperchat_footer_links(); ?></span>
        <?php echo site_copyright(); ?>
    </footer>
</body>
</html>
