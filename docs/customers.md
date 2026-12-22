# Customer organisations, contacts, sites and contracts

Tiny Tickets models the customers an IT department or managed service provider supports. Records are tenant-scoped and permission-gated:

- `customers.view` - read customer organisations, contacts and sites (granted to tenant administrators, incident/change/problem/service-request/asset/knowledge managers and coordinators).
- `customers.manage` - create/update customer organisations, contacts and sites (tenant administrators and incident managers).
- `contracts.view` / `contracts.manage` - read/manage contracts and entitlements (manage: tenant administrators and incident managers).

UI: **Customers** (`#/customers`) with Organisations, Contacts, Sites and Contracts tabs and data-driven create/edit modals (`config/forms/customer_*.json`). APIs live under `/api/customers/*` (`organisations`, `contacts`, `sites`, `contracts`; `GET`, `POST`, `PATCH /{id}`).

**Data-managed entitlement fields:** contract **Support hours** (`serviceHours`) and **Availability target** (`availabilityTarget`) and site **Service hours** are select fields backed by the tenant option lists `service_hours` and `availability_targets` (Data management -> Option lists; base entries in `config/itsm/lists.json`, tenant-specific entries in `tenant_value_lists.json`). `CustomerService` validates supplied values against the active list entries, so arbitrary free-text values are rejected with `422 validation_failed`; blank means "not set".

## Data model

| File | Record | Key fields |
| --- | --- | --- |
| `customer_organisations.json` | `CustomerOrganisationDTO` | `name`, unique `code`, `status` (`active`/`inactive`), `accountManagerId`, `description`, `source` (`manual`/`ldap`), `directoryId`, `directoryScope` |
| `customer_contacts.json` | `CustomerContactDTO` | `organisationId`, optional linked `userId`, `name`, unique `email` per tenant, `phone`, `jobTitle`, `location`, `preferredContactMethod`, `vip`, `active`, `source`, `externalId` (LDAP DN), `notes` |
| `customer_sites.json` | `CustomerSiteDTO` | `organisationId`, `name`, `country`, `location`, `address`, `timezone`, `serviceHours`, `active` |
| `customer_contracts.json` | `ContractDTO` | `organisationId`, `name`, unique `reference`, `status` (`draft`/`active`/`expired`/`cancelled`), `startDate`/`endDate`, `serviceHours`, `availabilityTarget`, optional `incidentResponseMinutes`/`incidentResolutionMinutes` SLA overrides, `coveredAssetIds`, `ownerId`, `notes` |

Validation enforces valid owner/account manager tenant users, existing organisations/CIs, unique codes/emails/references, valid dates (end >= start), supported timezones and positive SLA minutes (1-525,600).

## Contract resolution and SLA overrides

Tickets, service requests, CIs, changes and problems store optional `customerOrganisationId`, `contractId` (tickets/service requests also `customerContactId`, `siteId`; CIs also `siteId`). Staff forms expose these selects when the actor has `customers.view`/`contracts.view`; requesters cannot forge them.

When a ticket (or service request) is created:

- providing a contact/site/contract derives `customerOrganisationId` if omitted;
- contact/site/contract must belong to the selected organisation;
- if no contract is selected and exactly one **active** contract for the organisation covers the date and selected CIs (empty `coveredAssetIds` covers all), it is auto-selected;
- the contract's `incidentResponseMinutes` / `incidentResolutionMinutes` override the priority SLA targets for that incident, including after priority recalculations. Due dates are recalculated from `createdAt` using the override;
- if an agent creates a ticket for a customer contact without supplying requester fields, the requester snapshot is filled from that contact.

Changing a ticket's organisation clears old contact/site/contract links unless new values are supplied, and records a `customer_links_changed` internal audit event.

## LDAP / Active Directory-backed customer population

In an LDAP/AD tenant the configured directory **tree scope** (`baseDn`) + `userFilter` define the exact userbase the tenant is allowed to serve. Tiny Tickets does **not** bulk-import everyone in the tree.

Directory configuration fields (master administrators manage the connection; tenant administrators can manage role mappings for their own tenant):

- `autoProvision` (default true): enable just-in-time (JIT) provisioning.
- `defaultRole` (default `service_requester`): role used when no group mapping matches.
- `organisationName` / `organisationAttribute` (default attribute `company`): auto-create/link the customer organisation for discovered contacts. The attribute value wins; otherwise the default organisation name, else the tenant name. The organisation stores `source: ldap`, `directoryId` and `directoryScope: <baseDn>`.
- `groupAttribute` (default `memberOf`): directory attribute containing group memberships.
- `roleMappings`: list of `{group, role}` entries. Group matching is case-insensitive and accepts either the full DN or the CN/group name (e.g. `TinyTickets-Agents`).

Provisioning happens **only** when:

1. **The user signs in** (form login or HTTP/Apache Basic) with valid directory credentials inside the tree scope - the user is created as a tenant user (`authSource: ldap`, `externalId` DN, contact attributes, mapped roles/default role) and linked to a customer contact; or
2. **An agent acts on a directory user** - requester autocomplete (`GET /api/users/lookup` / `UserService::lookupContacts`) returns directory suggestions marked `directory: true` without importing them; when the agent logs an incident or service request for that email inside the tenant scope, that single user and contact are provisioned on demand.

Autocomplete also merges customer contacts and tenant users. Unknown emails outside the directory/filter are never provisioned and remain plain requester snapshots on tickets.

### Role mapping reconciliation

On every login (and agent-action provisioning) the directory groups are mapped to tenant-scoped role assignments:

- mapped assignments are tagged in `user.directoryRoleKeys`;
- on the next login old mapped assignments are removed and current mappings applied, while manual assignments made by administrators are preserved;
- for newly provisioned users with no matching mapping, `defaultRole` is applied (and tracked as replaceable by later group mappings);
- `master_administrator` and `tenant_administrator` can never be granted through mappings (validation rejects them; runtime sync also filters them).

### API endpoints

- `PUT /api/tenants/{id}/directory/role-mappings` with `{"roleMappings":[{"group":"TinyTickets-Agents","role":"incident_coordinator"}]}` - master administrators for any tenant, or the tenant's own administrators (`admin.users`/`admin.tenant`/`admin.auth`). The sanitized directory config returned by `GET /api/tenants/{id}/directory` includes `roleMappings` and never returns the bind password.
- `PUT /api/tenants/{id}/directory` and `POST /api/tenants/{id}/directory/test` are available to master administrators and to the tenant's own administrators with `admin.auth`; they preserve role mappings when the connection form omits them. `POST /api/tenants/{id}/directory/backend` switches between local and LDAP sign-in (switching to local requires an active tenant administrator and a new password).

### Security and operations notes

- The directory `baseDn`/`userFilter` are the security boundary for who can sign in via JIT; set `autoProvision: false` to disable automatic provisioning.
- LDAP bind passwords, directory connections, user password hashes and API tokens remain excluded from exports. Tenant export/import includes customer organisations/contacts/sites/contracts and clears `directoryId` on cloned LDAP-linked organisations.
- Tenant deletion cascade-purges the four customer files along with all other tenant data.
