<?php
// Shared <head> styles for login/forgot.php and login/reset.php (3wordid.com).
if (!isset($auth_page_title)) {
    $auth_page_title = '3WordID';
}
?>
<!DOCTYPE html>
<html lang="<?php echo current_lang(); ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?php echo htmlspecialchars($auth_page_title, ENT_QUOTES, 'UTF-8'); ?></title>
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
        .brand-mark{width:34px;height:34px;border-radius:10px;background:var(--navy);color:#fff;display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:800}
        .btn-header{display:inline-flex;align-items:center;height:36px;padding:0 14px;border-radius:10px;border:1px solid var(--line);background:#fff;color:var(--navy);text-decoration:none;font-size:14px;font-weight:600}
        .wrap{width:100%;max-width:440px;margin:48px auto 0;padding:0 24px 48px;flex:1}
        .eyebrow{color:var(--gold);font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;margin-bottom:8px}
        h1{font-size:32px;font-weight:800;letter-spacing:-.04em;margin-bottom:8px}
        .sub{color:var(--slate);font-size:15px;line-height:1.5;margin-bottom:24px}
        .flash{background:#fff;border:1px solid #ECEAE4;border-left:4px solid var(--gold);border-radius:14px;padding:12px 14px;color:var(--slate);font-size:14px;margin-bottom:16px}
        .card{background:#fff;border:1px solid #ECEAE4;border-radius:16px;padding:22px;box-shadow:var(--shadow)}
        label{display:block;font-size:13px;font-weight:600;margin:0 0 6px}
        input,select{width:100%;height:44px;border:1px solid var(--line);border-radius:10px;padding:0 12px;font:inherit;margin-bottom:14px;background:#fff;color:var(--navy)}
        input:focus,select:focus{outline:2px solid var(--navy);outline-offset:1px}
        .btn{width:100%;height:44px;border:0;border-radius:10px;background:var(--navy);color:#fff;font-weight:600;cursor:pointer;font-size:14px}
        .btn:hover{background:var(--navy-hover)}
        .hint{color:var(--muted);font-size:13px;text-align:center;margin-top:20px}
        .hint a{color:var(--navy);font-weight:600;text-decoration:none}
        footer{text-align:center;color:var(--muted);font-size:13px;padding:24px}
        @media (max-width:800px){.site-header{padding:14px 20px}h1{font-size:28px}.wrap{margin-top:32px}}
    </style>
</head>
<body>
    <header class="site-header">
        <a class="brand" href="../index.php"><span class="brand-mark"><img width="35" src="https://3WordID.com/img/3wid_big.png" alt=""></span>3WordID</a>
        <span><?php echo lang_switcher(); ?><a class="btn-header" href="email_login.php"><?php echo t('elogin.h1'); ?></a></span>
    </header>
    <main class="wrap">
        <div class="eyebrow"><?php echo t('login.account'); ?></div>
