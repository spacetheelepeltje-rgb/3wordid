<?php
require_once 'config.php';
require_once __DIR__ . '/../php/session_boot.php';
start_app_session();
require_once __DIR__ . '/../php/i18n.php'; // t(), current_lang(), lang_switcher()
require_once __DIR__ . '/../php/email_auth.php'; // email_auth_login()

if (current_user_from_session($conn)) {
    header('Location: ../3wid_list.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$error = '';
$id_value = '';
$country_value = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted_csrf = $_POST['csrf_token'] ?? '';
    $id_value = trim((string) ($_POST['identifier'] ?? $_POST['email'] ?? ''));
    $country_value = strtoupper(trim((string) ($_POST['country'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');

    if (!hash_equals($_SESSION['csrf_token'], $posted_csrf)) {
        $error = t_plain('common.session_expired');
    } else {
        // Checks live in php/email_auth.php (email, 3WordID or licence plate + password)
        $result = email_auth_login($conn, $id_value, $password, $country_value);
        if ($result['user_id'] > 0) {
            $plain_email = (string) ($result['email'] ?? '');
            establish_user_session($conn, $result['user_id'], $plain_email !== '' ? $plain_email : null);
            if (!empty($_POST['remember_me'])) {
                remember_issue($conn, $result['user_id'], '');
            }
            header('Location: ../3wid_list.php');
            exit;
        }
        $error = t_plain($result['error']);
    }
}
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo t('elogin.title'); ?></title>
    <link rel="icon" type="image/x-icon" href="../img/favicon.ico">
    <link href="/css/inter.css" rel="stylesheet">
    <style>
        :root {
            --navy:#0F1C3F; --navy-hover:#162756; --slate:#5B6478; --muted:#8A93A6;
            --line:#E6E3DC; --paper:#F7F6F3; --white:#FFFFFF; --gold:#B45309;
            --shadow:0 10px 30px rgba(15,28,63,.08);
        }
        *{box-sizing:border-box;margin:0;padding:0}
        body{font-family:Inter,system-ui,sans-serif;background:var(--paper);color:var(--navy);min-height:100vh;display:flex;flex-direction:column}
        .site-header{position:sticky;top:0;display:flex;align-items:center;justify-content:space-between;padding:16px 28px;background:var(--paper);border-bottom:1px solid var(--line)}
        .brand{display:flex;align-items:center;gap:10px;text-decoration:none;color:var(--navy);font-weight:800;letter-spacing:-.04em}
        .brand-mark{width:34px;height:34px;border-radius:10px;background:var(--navy);color:#fff;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;line-height:.9;text-align:center}
        .btn-header{display:inline-flex;align-items:center;height:36px;padding:0 14px;border-radius:10px;border:1px solid var(--line);background:#fff;color:var(--navy);text-decoration:none;font-size:14px;font-weight:600}
        .wrap{width:100%;max-width:440px;margin:48px auto 0;padding:0 24px 48px;flex:1}
        .eyebrow{color:var(--gold);font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;margin-bottom:8px}
        h1{font-size:32px;font-weight:800;letter-spacing:-.04em;margin-bottom:8px}
        .sub{color:var(--slate);font-size:15px;line-height:1.5;margin-bottom:24px}
        .flash{background:#fff;border:1px solid #ECEAE4;border-left:4px solid var(--gold);border-radius:14px;padding:12px 14px;color:var(--slate);font-size:14px;margin-bottom:16px}
        .card{background:#fff;border:1px solid #ECEAE4;border-radius:16px;padding:22px;box-shadow:var(--shadow)}
        label{display:block;font-size:13px;font-weight:600;margin:0 0 6px}
        input{width:100%;height:44px;border:1px solid var(--line);border-radius:10px;padding:0 12px;font:inherit;margin-bottom:14px;background:#fff;color:var(--navy)}
        input:focus{outline:2px solid var(--navy);outline-offset:1px}
        .btn{width:100%;height:44px;border:0;border-radius:10px;background:var(--navy);color:#fff;font-weight:600;cursor:pointer;font-size:14px}
        .btn:hover{background:var(--navy-hover)}
        .remember{display:flex;gap:10px;align-items:flex-start;margin:0 0 16px;font-size:14px;font-weight:500;color:var(--navy);cursor:pointer}
        .remember input{width:auto;height:auto;margin:3px 0 0;flex:0 0 auto}
        .remember small{display:block;color:var(--muted);font-size:12px;font-weight:400;margin-top:4px;line-height:1.4}
        .hint{color:var(--muted);font-size:13px;text-align:center;margin-top:20px}
        .hint a{color:var(--navy);font-weight:600;text-decoration:none}
        footer{text-align:center;color:var(--muted);font-size:13px;padding:24px}
        footer a{color:var(--muted);margin:0 8px;text-decoration:none}
        @media (max-width:800px){.site-header{padding:14px 20px}h1{font-size:28px}.wrap{margin-top:32px}}
    </style>
</head>
<body>
    <header class="site-header">
        <a class="brand" href="../index.php"><span class="brand-mark"><img width='35' src='https://3WordID.com/img/3wid_big.png'></span>3WordID</a>
  
        <span><?php echo lang_switcher(); ?><a class="btn-header" href="../index.php"><?php echo t('login.home'); ?></a></span>
    </header>

    <main class="wrap">
        <div class="eyebrow"><?php echo t('login.account'); ?></div>
        <h1><?php echo t('elogin.h1'); ?></h1>
        <p class="sub"><?php echo t('elogin.sub'); ?></p>

        <?php if ($error !== ''): ?>
            <div class="flash"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <form class="card" method="post" action="email_login.php" autocomplete="on">
            <label for="identifier"><?php echo t('login.identifier'); ?></label>
            <input id="identifier" name="identifier" type="text" required maxlength="255" autocomplete="username" autocapitalize="off" spellcheck="false" placeholder="<?php echo t('elogin.identifier_ph'); ?>" value="<?php echo htmlspecialchars($id_value, ENT_QUOTES, 'UTF-8'); ?>">

            <label for="login_country"><?php echo t('elogin.country'); ?></label>
            <?php echo email_auth_country_select($country_value); ?>

            <label for="password"><?php echo t('login.password'); ?></label>
            <input id="password" name="password" type="password" required placeholder="<?php echo t('elogin.password_ph'); ?>">

            <label class="remember">
                <input type="checkbox" name="remember_me" value="1">
                <span><?php echo t('login.remember'); ?><small><?php echo t('login.remember_hint'); ?></small></span>
            </label>

            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
            <button class="btn" type="submit"><?php echo t('elogin.submit'); ?></button>
        </form>

        <p class="hint">
            <?php echo t_raw('elogin.forgot'); ?><br>
            <?php echo t_raw('elogin.hint1'); ?><br>
            <?php echo t_raw('login.use_google'); ?>
        </p>
    </main>

    <footer>
        <?php echo site_copyright(); ?>
    </footer>
</body>
</html>
