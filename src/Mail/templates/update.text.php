<?php
/**
 * Plain-text transactional update email.
 *
 * @var string      $tenantName
 * @var string      $requesterName
 * @var string      $headline
 * @var string      $intro
 * @var string      $ticketNumber
 * @var string      $ticketTitle
 * @var string      $statusLabel
 * @var string|null $comment
 * @var string      $supportEmail
 * @var string      $portalUrl
 * @var string      $privacyUrl
 * @var string      $unsubscribeUrl
 * @var string      $feedbackUrl
 */
?>
<?= $headline ?>

Hello <?= $requesterName ?>, 

<?= $intro ?>

<?php if ($comment !== null && $comment !== ''): ?>
---
<?= $comment ?>

---
<?php endif; ?>
Incident: <?= $ticketNumber ?> — <?= $ticketTitle ?>

Current status: <?= $statusLabel ?>


View the service desk: <?= $portalUrl ?>
<?php if (($feedbackUrl ?? '') !== ''): ?>
How did we do? Rate the support you received (one short question): <?= $feedbackUrl ?>
<?php endif; ?>

Why did you receive this email?
This is a transactional service update about an incident you or someone on your behalf logged with <?= $tenantName ?>. It contains no internal notes, marketing or tracking. Your data is processed only to handle your incident. Read more: <?= $privacyUrl ?>

You can stop these email updates at any time: <?= $unsubscribeUrl ?>

<?php if ($supportEmail === 'the service desk'): ?>
Need help? Contact the service desk through the portal above.
<?php else: ?>
Need help? Contact <?= $supportEmail ?>.
<?php endif; ?>
