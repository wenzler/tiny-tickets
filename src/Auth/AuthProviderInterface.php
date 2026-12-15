<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use TinyTickets\Core\Request;
use TinyTickets\Dto\UserDTO;

/**
 * Pluggable identity provider.
 *
 * Tiny Tickets ships with HTTP Basic authentication (which also covers Apache
 * Basic Auth when REMOTE_USER + the Authorization header are forwarded). A
 * future LDAP/AD, OIDC or SAML provider only needs to implement this
 * interface and be registered in App::makeAuthManager(); controllers,
 * services, sessions, CSRF and the UI stay unchanged.
 *
 * Provider contract:
 *  - credentialsFingerprint() returns null when the request carries no
 *    credentials for this provider, or a non-secret fingerprint when it does.
 *    The fingerprint is used only to avoid re-verifying the same credentials
 *    on every request inside an existing session.
 *  - authenticate() returns the matching UserDTO from secrets.json (for LDAP
 *    this would be the mapped/provisioned local user) or null. Invalid
 *    credentials must throw HttpException(401).
 */
interface AuthProviderInterface
{
    public function name(): string;

    /** Non-secret fingerprint of the credentials present on the request, or null when none apply. */
    public function credentialsFingerprint(Request $request): ?string;

    public function authenticate(Request $request): ?UserDTO;
}
