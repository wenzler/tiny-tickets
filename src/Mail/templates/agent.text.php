<?php
/**
 * Plain-text staff notification. No customer secrets, internal note bodies or
 * resolution details are included; it points back to the incident in the UI.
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
?>
<?= $headline ?>

<?= $intro ?>

Incident: <?= $ticketNumber ?> - <?= $ticketTitle ?>

Current status: <?= $statusLabel ?>

Open the incident: <?= $portalUrl ?>

This is an automated staff notification from <?= $tenantName ?>. Sensitive details stay in Tiny Tickets; sign in to view the full record. Privacy information: <?= $privacyUrl ?>
