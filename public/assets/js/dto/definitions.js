/**
 * DTO definitions shared between the API and the UI (JSDoc typedefs).
 * The PHP DTO classes in src/Dto/ are the source of truth; keep these shapes
 * in sync when the API changes. Transformers in transformers/view-models.js
 * turn these DTOs into presentation-friendly view models.
 *
 * @typedef {Object} RequesterDTO
 * @property {string} name
 * @property {string} email
 * @property {boolean} notifyRequester
 * @property {string|null} emailPreferenceUpdatedAt
 * @property {string|null} emailPreferenceSource
 *
 * @typedef {Object} SlaDTO
 * @property {number} responseTargetMinutes
 * @property {number} resolutionTargetMinutes
 * @property {string} responseDueAt
 * @property {string} resolutionDueAt
 * @property {string|null} firstResponseAt
 * @property {string|null} resolvedAt
 * @property {string|null} pausedAt
 * @property {number} pausedMs
 * @property {boolean} paused
 * @property {'pending'|'met'|'breached'} responseState
 * @property {'pending'|'met'|'breached'|'cancelled'} resolutionState
 * @property {boolean} responseBreached
 * @property {boolean} resolutionBreached
 * @property {boolean} breached
 * @property {number} responseRemainingMs
 * @property {number} resolutionRemainingMs
 * @property {boolean} atRisk
 *
 * @typedef {Object} TicketListItemDTO
 * @property {string} id
 * @property {string} number
 * @property {'incident'} type
 * @property {string} title
 * @property {string} status
 * @property {string} statusLabel
 * @property {string} statusColor
 * @property {string} statusIcon
 * @property {string} priority
 * @property {string} priorityLabel
 * @property {string} priorityShortLabel
 * @property {string} priorityColor
 * @property {string} priorityIcon
 * @property {string} impact
 * @property {string} urgency
 * @property {boolean} majorIncident
 * @property {string} category
 * @property {string} categoryLabel
 * @property {string|null} subcategory
 * @property {string|null} subcategoryLabel
 * @property {string} channel
 * @property {string} channelLabel
 * @property {string} requesterName
 * @property {string} requesterEmail
 * @property {string[]} assetIds linked configuration item ids
 * @property {Array<Object>} assets linked CI summaries
 * @property {number} assetCount
 * @property {string|null} groupId
 * @property {string|null} groupName
 * @property {string|null} assigneeId
 * @property {string|null} assigneeName
 * @property {string} createdAt
 * @property {string} updatedAt
 * @property {string|null} resolvedAt
 * @property {string|null} closedAt
 * @property {number} version
 * @property {SlaDTO} sla
 *
 * @typedef {Object} TicketDetailDTO
 * @property {string} description
 * @property {RequesterDTO} requester
 * @property {string|null} assigneeEmail
 * @property {string|null} resolutionCode
 * @property {string|null} resolutionCodeLabel
 * @property {string|null} resolutionNotes
 * @property {string[]} allowedTransitions
 * @property {string[]} statusOptions
 * @property {{canUpdate:boolean, canComment:boolean, canCommentInternal:boolean, canAssign:boolean}} permissions
 * @property {Array<Object>} comments
 * @property {Array<Object>} events
 * @property {Array<Object>} timeline
 *
 * @typedef {Object} UserDTO
 * @property {string} id
 * @property {string} tenantId
 * @property {string} name
 * @property {string} email
 * @property {string} title
 * @property {string} role
 * @property {string} roleLabel
 * @property {string} roleColor
 * @property {string[]} roles
 * @property {string[]} groupIds
 * @property {Array<{id:string,name:string,code:string,active:boolean}>} groups
 * @property {boolean} active
 * @property {string} createdAt
 * @property {string} updatedAt
 * @property {string|null} lastLoginAt
 *
 * @typedef {Object} GroupDTO
 * @property {string} id
 * @property {string} tenantId
 * @property {string} name
 * @property {string} code
 * @property {string} description
 * @property {string|null} email
 * @property {string} routingStrategy
 * @property {string} routingStrategyLabel
 * @property {boolean} active
 * @property {Array<Object>} members
 * @property {number} memberCount
 * @property {number} activeMemberCount
 *
 * @typedef {Object} RoutingRuleDTO
 * @property {string} id
 * @property {string} name
 * @property {string} description
 * @property {number} order
 * @property {boolean} active
 * @property {'all'|'any'} match
 * @property {string|null} category
 * @property {string|null} priority
 * @property {string|null} channel
 * @property {string[]} keywords
 * @property {string} groupId
 * @property {string|null} groupName
 * @property {string} strategy
 * @property {string} strategyLabel
 *
 * @typedef {Object} TenantDTO
 * @property {string} id
 * @property {string} name
 * @property {string} slug
 * @property {string|null} supportEmail
 * @property {string} timezone
 * @property {string} brandColor
 * @property {boolean} isCurrent
 *
 * @typedef {Object} OutboxMessageDTO
 * @property {string} id
 * @property {string} ticketId
 * @property {string} ticketNumber
 * @property {string} kind
 * @property {string} kindLabel
 * @property {string} recipient
 * @property {string} subject
 * @property {'queued'|'sent'|'failed'} status
 * @property {string} statusLabel
 * @property {string} statusColor
 * @property {string|null} transport
 * @property {string|null} error
 * @property {number} attempts
 * @property {string} createdAt
 * @property {string|null} sentAt
 *
 * @typedef {Object} FormTemplateDTO
 * @property {string} id
 * @property {string} title
 * @property {string} [description]
 * @property {string} [submitLabel]
 * @property {Array<Object>} [sections]
 * @property {Array<Object>} fields
 *
 * @typedef {Object} AssetDTO
 * @property {string} id
 * @property {string} tenantId
 * @property {string} ciNumber
 * @property {string} name
 * @property {'service'|'software'|'server'} type
 * @property {string} typeLabel
 * @property {string} typeColor
 * @property {string} typeIcon
 * @property {string} description
 * @property {'planned'|'active'|'maintenance'|'decommissioned'} lifecycleStatus
 * @property {string} lifecycleLabel
 * @property {string} lifecycleColor
 * @property {string} lifecycleIcon
 * @property {string} criticality
 * @property {string} criticalityLabel
 * @property {string} criticalityColor
 * @property {string} criticalityIcon
 * @property {string} environment
 * @property {string} environmentLabel
 * @property {string|null} ownerId
 * @property {string|null} ownerName
 * @property {string|null} supportGroupId
 * @property {string|null} supportGroupName
 * @property {string|null} location
 * @property {string|null} serviceHours
 * @property {string|null} availabilityTarget
 * @property {string|null} vendor
 * @property {string|null} version
 * @property {string|null} licenseType
 * @property {string|null} licenseTypeLabel
 * @property {number|null} licenseCount
 * @property {string|null} licenseExpiry
 * @property {string|null} hostname
 * @property {string|null} ipAddress
 * @property {string|null} operatingSystem
 * @property {string|null} model
 * @property {string|null} serialNumber
 * @property {string|null} assetTag
 * @property {string|null} goLiveDate
 * @property {string|null} endOfSupportDate
 * @property {string|null} reviewDate
 * @property {string|null} notes
 * @property {string|null} decommissionedAt
 * @property {string|null} decommissionReason
 * @property {string|null} decommissionedById
 * @property {string|null} decommissionedByName
 * @property {boolean} isDecommissioned
 * @property {boolean} canEdit
 * @property {boolean} canDecommission
 * @property {boolean} canReactivate
 * @property {number} incidentCount
 * @property {number} openIncidentCount
 * @property {Array<Object>} [linkedIncidents] present on GET /api/assets/{id}
 * @property {number} [linkedTotal]
 * @property {string} createdAt
 * @property {string} updatedAt
 *
 * @typedef {Object} AuthContextDTO
 * @property {UserDTO} user
 * @property {TenantDTO} tenant
 * @property {TenantDTO[]} tenants
 * @property {string[]} permissions
 * @property {Object} meta
 * @property {string} serverTime
 */

export {};
