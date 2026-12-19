<?php
/** @var string $tenantName @var string $recipientName @var string $headline @var string $intro @var string $entityLabel @var string $reference @var string $portalUrl @var string $privacyUrl */
$e = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title><?= $e($headline) ?></title></head>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2937; line-height: 1.5;">
  <h1 style="font-size: 20px;"><?= $e($headline) ?></h1>
  <p>Hi <?= $e($recipientName) ?>,</p>
  <p><?= $e($intro) ?></p>
  <p><strong><?= $e($entityLabel) ?>:</strong> <?= $e($reference) ?></p>
  <p><a href="<?= $e($portalUrl) ?>">Open Tiny Tickets</a> to review the clock, linked configuration items and ownership.</p>
  <p style="font-size: 12px; color: #6b7280;">You are receiving this operational alert as the assigned owner, support queue or tenant escalation contact for <?= $e($tenantName) ?>.<br>
  <a href="<?= $e($privacyUrl) ?>">Privacy</a></p>
</body>
</html>
