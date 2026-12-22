<?php
/**
 * Plain-text transactional update for a Work Plaza service request.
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
?>
<?= $headline ?>

Hello <?= $requesterName ?>,

<?= $intro ?>

<?php if ($comment !== null && $comment !== ''): ?>
---
<?= $comment ?>

---
<?php endif; ?>
Service request: <?= $requestReference ?> - <?= $requestTitle ?>

Current status: <?= $statusLabel ?>

View your requests: <?= $portalUrl ?>

Why did you receive this email?
This is a transactional service update about a request you logged with <?= $tenantName ?>. It contains no internal notes, marketing or tracking. Your data is processed only to handle your request. Read more: <?= $privacyUrl ?>
