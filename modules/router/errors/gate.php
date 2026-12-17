<?php
    // A gate's password form (router 3.5.0, modules/router/gate.php). A
    // project may restyle it with its own gate.php in its base directory.
    // $router->gateForm: ['action' => this page's URL, 'field' => the hidden
    // field's name, 'error' => '' or why the last try failed, 'wait' => seconds
    // to wait before trying again, 0 when the form may be used].
    $gate = $router->gateForm;
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Protected page</title>
<style>
body{font-family:system-ui,sans-serif;background:#f6f7f9;color:#1c2330;display:grid;place-items:center;min-height:100vh;margin:0;padding:16px;box-sizing:border-box}
main{background:#fff;border:1px solid #e3e6eb;border-radius:12px;padding:32px;max-width:380px;width:100%;box-sizing:border-box}
h1{font-size:20px;margin:0 0 8px}p{color:#5b6472;margin:0 0 20px}label{display:block;font-size:14px;margin-bottom:6px}
input{width:100%;box-sizing:border-box;padding:10px;border:1px solid #c9ced6;border-radius:8px;font-size:16px;margin-bottom:12px}
button{width:100%;padding:10px;border:0;border-radius:8px;background:#1c2330;color:#fff;font-size:15px;cursor:pointer}
.err{color:#b42318;margin:-4px 0 12px}
</style>
</head>
<body>
<main>
<h1>Protected page</h1>
<?php if ($gate['wait'] > 0): ?>
<p>Too many wrong tries. Wait <?= $e(max(1, (int)ceil($gate['wait'] / 60))) ?> minute<?= ceil($gate['wait'] / 60) > 1 ? 's' : '' ?> and try again.</p>
<?php else: ?>
<p>Enter the password you were given to open this page.</p>
<form method="post" action="<?= $e($gate['action']) ?>" id="gate">
<input type="hidden" name="<?= $e($gate['field']) ?>" value="1">
<label for="pw">Password</label>
<input id="pw" name="password" type="password" autocomplete="current-password" autofocus>
<?php if ($gate['error'] !== ''): ?><p class="err"><?= $e($gate['error']) ?></p><?php endif; ?>
<button type="submit">Open</button>
</form>
<script>
// Enter opens the page wherever the focus is. An empty password is not sent
// (the router also ignores one, without counting it as an attempt).
(function () {
    var form = document.getElementById('gate'), pw = document.getElementById('pw');
    function send() {
        if (pw.value === '') { pw.focus(); return; }
        form.requestSubmit ? form.requestSubmit() : form.submit();
    }
    form.addEventListener('submit', function (ev) {
        if (pw.value === '') { ev.preventDefault(); pw.focus(); }
    });
    document.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Enter' || ev.isComposing || ev.target === pw || (ev.target && ev.target.closest && ev.target.closest('button'))) { return; }
        ev.preventDefault();
        send();
    });
})();
</script>
<?php endif; ?>
</main>
</body>
</html>
