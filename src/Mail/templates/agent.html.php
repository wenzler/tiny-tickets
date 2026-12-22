<?php
/**
 * HTML staff notification. Inline CSS only; no remote images or tracking.
 *
 * @var string $tenantName
 * @var string $headline
 * @var string $intro
 * @var string $ticketNumber
 * @var string $ticketTitle
 * @var string $statusLabel
 * @var string $priorityLabel
 * @var string $portalUrl
 * @var string $privacyUrl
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
            <div style="font-size:13px;letter-spacing:0.06em;text-transform:uppercase;color:#93c5fd;font-weight:700;"><?= Html::e($tenantName) ?> - Staff notification</div>
            <div style="font-size:22px;font-weight:700;color:#f8fafc;margin-top:6px;"><?= Html::e($headline) ?></div>
          </td>
        </tr>
        <tr>
          <td style="padding:28px;">
            <p style="margin:0 0 18px;font-size:15px;line-height:1.6;color:#374151;"><?= Html::e($intro) ?></p>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 22px;background-color:#f8fafc;border:1px solid #e5e7eb;border-radius:10px;">
              <tr>
                <td style="padding:14px 16px;">
                  <div style="font-size:12px;text-transform:uppercase;letter-spacing:0.05em;color:#6b7280;font-weight:700;">Incident</div>
                  <div style="font-size:16px;font-weight:700;color:#111827;margin-top:4px;"><?= Html::e($ticketNumber) ?> - <?= Html::e($ticketTitle) ?></div>
                  <div style="font-size:14px;color:#374151;margin-top:8px;">Current status: <strong><?= Html::e($statusLabel) ?></strong></div>
                </td>
              </tr>
            </table>
            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 24px;">
              <tr>
                <td style="border-radius:8px;background-color:#2563eb;">
                  <a href="<?= Html::e($portalUrl) ?>" style="display:inline-block;padding:11px 20px;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;">Open in Tiny Tickets</a>
                </td>
              </tr>
            </table>
            <div style="border-top:1px solid #e5e7eb;padding-top:16px;font-size:12px;line-height:1.65;color:#6b7280;">
              <p style="margin:0 0 8px;">Automated staff notification from <?= Html::e($tenantName) ?>. Sensitive details stay in Tiny Tickets; sign in to view the full record.</p>
              <p style="margin:0;"><a href="<?= Html::e($privacyUrl) ?>" style="color:#2563eb;">Privacy information</a></p>
              <p style="margin:8px 0 0;color:#9ca3af;">Tiny Tickets - automated service message</p>
            </div>
          </td>
        </tr>
      </table>
    </td>
  </tr>
</table>
</body>
</html>
