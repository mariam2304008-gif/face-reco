<?php
$code = isset($_GET['code']) ? (int)$_GET['code'] : 404;

$errors = [
    403 => ['Access denied', "You don't have permission to view this page."],
    404 => ['Page not found', "We couldn't find the page you were looking for. It may have been moved, or the link might be wrong."],
    500 => ['Something went wrong', "We hit a problem on our side. Please try again in a moment."],
];

if (!isset($errors[$code])) {
    $code = 404;
}

http_response_code($code);
[$title, $message] = $errors[$code];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $code ?> – <?= htmlspecialchars($title) ?></title>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700;800&family=JetBrains+Mono:wght@400;500;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../css/CampusPages.css">
</head>
<body class="campus-page">
  <main class="error-wrap">
    <section class="panel error-card">
      <div class="eyebrow"><span class="eyebrow-dot"></span>SOMETHING WENT WRONG</div>
      <div class="error-code"><?= $code ?></div>
      <h1><?= htmlspecialchars($title) ?></h1>
      <p class="page-lede"><?= htmlspecialchars($message) ?></p>
      <div class="error-actions">
        <a class="button button-primary" href="Userdash.html">Back to dashboard</a>
        <button class="button button-soft" type="button" onclick="history.back()">Go back</button>
      </div>
    </section>
  </main>
</body>
</html>