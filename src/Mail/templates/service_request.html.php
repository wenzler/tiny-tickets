<?php
/**
 * HTML transactional update for a Work Plaza service request.
 *
 * @var string      $tenantName
 * @var string      $requesterName
 * @var string      $headline
 * @var string      $intro
 * @var string      $requestReference
 * @var string      $requestTitle
 * @var string      $statusLabel
 * @var string|null $comment
 * @var string      $portalUrl
 * @var string      $privacyUrl
 */
use TinyTickets\Support\Html;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= Html::e($headline) ?></title>
</head>
<body style="margin:0;padding:0;background-color:#0b1020;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2937;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#0b1020;padding:28px 12px;">
  <tr>
    <td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background-color:#ffffff;border-radius:14px;overflow:hidden;border:1px solid #1e293b;">
        <tr>
          <td style="background-color:#111827;padding:20px 28px;border-bottom:3px solid #4f8cff;">
            <div style="font-size:13px;letter-spacing:0.06em;text-transform:uppercase;color:#93c5fd;font-weight:700;"><?= Html::e($tenantName) ?> · Work Plaza</div>
            <div style="font-size:22px;font-weight:700;color:#f8fafc;margin-top:6px;"><?= Html::e($headline) ?></div>
          </td>
        </tr>
        <tr>
          <td style="padding:28px;">
            <p style="margin:0 0 14px;font-size:15px;line-height:1.6;">Hello <?= Html::e($requesterName) ?>,</p>
            <p style="margin:0 0 18px;font-size:15px;line-height:1.6;color:#374151;"><?= Html::e($intro) ?></p>
            <?php if ($comment !== null && $comment !== ''): ?>
            <div style="margin:0 0 20px;padding:14px 16px;background-color:#f8fafc;border-left:4px solid #4f8cff;border-radius:6px;font-size:15px;line-height:1.6;color:#111827;">
              <?= Html::nl2br($comment) ?>
            </div>
            <?php endif; ?>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;background-color:#f8fafc;border:1px solid #e5e7eb;border-radius:10px;">
              <tr>
                <td style="padding:14px 16px;">
                  <div style="font-size:12px;text-transform:uppercase;letter-spacing:0.05em;color:#6b7280;font-weight:700;">Service request</div>
                  <div style="font-size:16px;font-weight:700;color:#111827;margin-top:4px;"><?= Html::e($requestReference) ?> — <?= Html::e($requestTitle) ?></div>
                  <div style="font-size:14px;color:#374151;margin-top:8px;">Current status: <strong><?= Html::e($statusLabel) ?></strong></div>
                </td>
              </tr>
            </table>
            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 24px;">
              <tr>
                <td style="border-radius:8px;background-color:#2563eb;">
                  <a href="<?= Html::e($portalUrl) ?>" style="display:inline-block;padding:11px 20px;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;">Open Work Plaza</a>
                </td>
              </tr>
            </table>
            <div style="border-top:1px solid #e5e7eb;padding-top:16px;font-size:12px;line-height:1.65;color:#6b7280;">
              <p style="margin:0 0 8px;"><strong>Why did you receive this email?</strong><br>
              This is a transactional service update about a request you logged with <?= Html::e($tenantName) ?>. It is not marketing, contains no internal notes and uses no tracking pixels. Your personal data is processed only to handle your request.</p>
              <p style="margin:0 0 8px;"><a href="<?= Html::e($privacyUrl) ?>" style="color:#2563eb;">Privacy information</a></p>
              <p style="margin:0;color:#9ca3af;">Work Plaza · automated service message</p>
            </div>
          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>
</body>
</html>
