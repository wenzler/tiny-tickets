/**
 * Privacy & data page. Shared by the authenticated shell and the public
 * (email footer) route, so recipients can read how their data is handled
 * without signing in.
 */
import { store } from '../core/store.js';
import { renderShell, renderPublicLayout } from '../ui/shell.js';
import { escapeHtml } from '../core/dom.js';

function privacyContentHtml({ supportEmail = null, publicView = false }) {
  const contact = supportEmail
    ? `<a href="mailto:${escapeHtml(supportEmail)}" class="fw-semibold">${escapeHtml(supportEmail)}</a>`
    : (publicView ? 'the service desk address shown in your incident email' : 'your service desk administrator');

  const cards = [
    {
      icon: 'bi-database-lock',
      title: 'What we store for an incident',
      items: [
        '<strong>Requester details:</strong> name and email address, plus whether update emails are enabled.',
        '<strong>Incident content:</strong> summary, description, category, impact, urgency, priority, status, SLA timestamps, linked configuration items (services, software, servers) and assignment to a group or agent.',
        '<strong>Conversation:</strong> public replies, internal notes and an audit timeline of changes.',
        '<strong>Email record:</strong> queued update emails, delivery status and attempts.',
      ],
      footer: 'Tiny Tickets has no analytics, advertising pixels, third-party embeds or remote fonts.',
    },
    {
      icon: 'bi-folder2',
      title: 'Where the data lives',
      items: [
        'Incidents, tenants, groups, routing rules, counters and the email outbox are JSON documents in a protected <code>data/</code> directory outside the public web root.',
        'Users, password hashes, role assignments and support-group memberships live in <code>secrets.json</code>. Passwords are stored only as <code>password_hash()</code> digests.',
        'The data directory is denied by web-server rules and <code>secrets.json</code> is restricted to the application owner on POSIX hosts.',
        'All front-end libraries are bundled locally; the browser talks only to this installation.',
      ],
    },
    {
      icon: 'bi-envelope-check',
      title: 'Email updates on incidents',
      items: [
        '<strong>Lawful basis:</strong> handling your incident request and keeping you informed is necessary to respond to you (steps prior to a contract / the organisation’s legitimate interest in resolving IT incidents). These are transactional service updates, never marketing.',
        'Emails go only to the requester’s address — never CC, BCC, marketing lists or other requesters.',
        '<strong>Never included:</strong> internal notes, resolution notes, assignee names, priority, SLA data, routing rules, linked configuration items or other incidents.',
        'No tracking pixels, remote images or rewritten links. Messages are plain, minimal and state why they were sent.',
        'Every email links to this page and includes a personal unsubscribe link. Using it stops future incident emails immediately; the preference change is recorded in the incident timeline.',
        'Internal notes and internal resolution notes are never emailed, whatever the preference.',
      ],
    },
    {
      icon: 'bi-person-check',
      title: 'Your choices and rights',
      items: [
        '<strong>Access &amp; rectification:</strong> ask the service desk for a copy of your incident data or to correct it.',
        '<strong>Erasure, restriction &amp; objection:</strong> contact the service desk. Requests are handled under the organisation’s GDPR procedures and applicable retention obligations.',
        '<strong>Withdraw email updates:</strong> use the unsubscribe link in any incident email or ask the service desk — no sign-in is required.',
        '<strong>Complaints:</strong> you may contact the service desk first and also lodge a complaint with your local data protection supervisory authority.',
      ],
      footer: 'Do not put special-category or unrelated personal data in free-text fields; describe only what is needed to resolve the incident.',
    },
    {
      icon: 'bi-clock-history',
      title: 'Retention and security',
      items: [
        'The operating organisation decides how long incident records and email logs are kept. Tiny Tickets does not automatically delete incident history in version 1, so define a retention schedule before production use.',
        'Role-based access is enforced on every API request. Agents only see incidents assigned to them, routed to their support groups, or requested by them; requesters only see their own incidents.',
        'Tenant isolation is enforced in the data layer: every query is scoped to the signed-in user’s active tenant.',
        'Sessions use HttpOnly, SameSite=Lax cookies, regenerated IDs and per-session CSRF tokens. Sign-in attempts are rate-limited.',
      ],
    },
  ];

  return `
    <div class="tt-card mb-4">
      <div class="tt-card-body d-flex flex-column flex-md-row gap-4 align-items-md-center">
        <span class="tt-stat-icon" style="--stat-color:#2fbf8f;width:58px;height:58px;font-size:1.55rem;flex:0 0 auto;"><i class="bi bi-shield-check" aria-hidden="true"></i></span>
        <div>
          <h2 class="h4 fw-bold mb-2">Privacy by design, not as an afterthought</h2>
          <p class="text-body-secondary mb-0" style="line-height:1.65;">Tiny Tickets collects only what is needed to log, route and resolve an incident. Update emails are deliberately minimal, internal working notes stay internal, and no tracking or third-party services are involved.</p>
        </div>
      </div>
    </div>
    <div class="tt-privacy-grid mb-4">
      ${cards.map((card) => `
        <section class="tt-card tt-privacy-card">
          <div class="tt-card-head">
            <h2 class="tt-card-title"><i class="bi ${card.icon}" aria-hidden="true"></i>${card.title}</h2>
          </div>
          <div class="tt-card-body pt-0">
            <ul>${card.items.map((item) => `<li>${item}</li>`).join('')}</ul>
            ${card.footer ? `<p class="small text-body-secondary mt-3 mb-0">${card.footer}</p>` : ''}
          </div>
        </section>`).join('')}
    </div>
    <div class="tt-card">
      <div class="tt-card-body d-flex flex-column flex-md-row justify-content-between gap-3 align-items-md-center">
        <div>
          <h2 class="tt-card-title mb-1"><i class="bi bi-envelope-at" aria-hidden="true"></i>Privacy contact</h2>
          <p class="small text-body-secondary mb-0">For access, correction, erasure, restriction or objection requests about an incident, contact ${contact}.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
          ${publicView ? '<a class="btn btn-outline-secondary" href="#/login"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Back to sign in</a>' : ''}
          ${supportEmail && !publicView ? '<span class="tt-chip"><i class="bi bi-envelope" aria-hidden="true"></i>Service desk contact configured</span>' : ''}
        </div>
      </div>
    </div>`;
}

export function renderPrivacyPage() {
  const supportEmail = store.state.authenticated ? (store.state.tenant?.supportEmail || null) : null;
  if (store.state.authenticated) {
    const shell = renderShell({
      path: '/privacy',
      title: 'Privacy & data',
      subtitle: 'How Tiny Tickets handles incident data, email updates and your rights.',
      contentHtml: privacyContentHtml({ supportEmail, publicView: false }),
    });
    return;
  }
  renderPublicLayout({
    showBrandLink: true,
    topRightHtml: '<a class="btn btn-sm btn-primary" href="#/login"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Sign in</a>',
    contentHtml: `
      <div class="tt-public-card tt-public-card-wide" style="max-width:1060px;background:transparent;border:0;box-shadow:none;padding:0;">
        <div class="tt-setup-head" style="margin-bottom:22px;">
          <span class="tt-eyebrow">Trust centre</span>
          <h1>Privacy &amp; data</h1>
          <p>How this service desk handles your incident data and email updates.</p>
        </div>
        ${privacyContentHtml({ supportEmail, publicView: true })}
      </div>`,
  });
}
