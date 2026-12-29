/**
 * Backend boundary for the browser application.
 *
 * Pages and UI components only call `dataSource.*`; they never call fetch()
 * directly. To replace the JSON/PHP backend, implement another class with the
 * same method signatures and export it as `dataSource` from data/index.js.
 *
 * Every method returns plain DTO objects (see dto/definitions.js). List
 * endpoints resolve to `{ total: number, rows: DTO[] }` so they can feed
 * bootstrap-table directly; single resources resolve to the DTO itself.
 */
export class HttpDataSource {
  constructor(http) {
    this.http = http;
    this.formCache = new Map();
  }

  clearFormCache() {
    this.formCache.clear();
  }

  // --- Setup & authentication -------------------------------------------
  async setupStatus() {
    return (await this.http.get('/setup/status')).data;
  }

  async completeSetup(payload) {
    return (await this.http.post('/setup/complete', payload)).data;
  }

  async session(tenant = '') {
    const query = tenant ? { tenant } : undefined;
    return (await this.http.get('/auth/session', query)).data;
  }

  async publicTenants() {
    return (await this.http.get('/auth/tenants')).data;
  }

  async login(email, password, tenant = '') {
    const payload = { email, password };
    if (tenant) payload.tenant = tenant;
    return (await this.http.post('/auth/login', payload)).data;
  }

  async logout() {
    return (await this.http.post('/auth/logout', {})).data;
  }

  async getContext() {
    return (await this.http.get('/auth/context')).data;
  }

  async getAccessCatalog() {
    return (await this.http.get('/auth/access')).data;
  }

  async getEffectiveAccess(context = {}) {
    const query = {};
    Object.entries(context && typeof context === 'object' ? context : {}).forEach(([key, value]) => {
      if (value === undefined || value === null || value === '') return;
      if ((key === 'query' || key === 'input') && typeof value === 'object') {
        query[key] = JSON.stringify(value);
      } else {
        query[key] = value;
      }
    });
    return (await this.http.get('/auth/effective-access', query)).data;
  }

  async callAppMethod({ httpMethod = 'GET', path, params = {}, query = {}, body = undefined } = {}) {
    if (typeof path !== 'string' || !path.startsWith('/api/')) {
      throw new Error('Framework method path must be an absolute /api path.');
    }
    let resolved = path;
    Object.entries(params && typeof params === 'object' ? params : {}).forEach(([key, value]) => {
      if (value === undefined || value === null) return;
      const encoded = encodeURIComponent(String(value));
      resolved = resolved.replace(new RegExp(`\\{${key}\\}|:${key}(?=/|$)`, 'g'), encoded);
    });
    const transportQuery = {};
    Object.entries(query && typeof query === 'object' ? query : {}).forEach(([key, value]) => {
      if (value === undefined || value === null || value === '') return;
      if (Array.isArray(value)) transportQuery[key] = value.map(String).join(',');
      else if (typeof value === 'boolean') transportQuery[key] = value ? 'true' : 'false';
      else if (typeof value === 'object') transportQuery[key] = JSON.stringify(value);
      else transportQuery[key] = value;
    });
    const upper = String(httpMethod || 'GET').toUpperCase();
    const options = { query: transportQuery };
    if (!['GET', 'HEAD'].includes(upper) && body !== undefined) options.body = body;
    return this.http.request(upper, resolved.slice(4), options);
  }

  async switchTenant(tenantId) {
    return (await this.http.post('/auth/switch-tenant', { tenantId })).data;
  }

  async forgotPassword(payload) {
    return (await this.http.post('/auth/password/forgot', payload)).data;
  }

  async resetPassword(payload) {
    return (await this.http.post('/auth/password/reset', payload)).data;
  }

  async acceptInvite(payload) {
    return (await this.http.post('/auth/invite/accept', payload)).data;
  }

  async verifyMfa(challengeId, code) {
    return (await this.http.post('/auth/mfa/verify', { challengeId, code })).data;
  }

  async getMfaStatus() {
    return (await this.http.get('/auth/mfa/status')).data;
  }

  async beginMfa() {
    return (await this.http.post('/auth/mfa/begin', {})).data;
  }

  async confirmMfa(code) {
    return (await this.http.post('/auth/mfa/confirm', { code })).data;
  }

  async disableMfa(payload) {
    return (await this.http.post('/auth/mfa/disable', payload)).data;
  }

  async listAuthSessions() {
    return (await this.http.get('/auth/sessions')).data;
  }

  async revokeAuthSession(id) {
    return (await this.http.delete(`/auth/sessions/${encodeURIComponent(id)}`)).data;
  }

  async revokeOtherAuthSessions() {
    return (await this.http.post('/auth/sessions/revoke-others', {})).data;
  }

  async listAuthEvents(params = {}) {
    return (await this.http.get('/auth/events', params)).data;
  }

  async oidcStart(tenant, returnTo = '') {
    return (await this.http.get('/auth/oidc/start', { tenant, returnTo })).data;
  }

  async getTenantAuthConfig(tenantId) {
    return (await this.http.get(`/tenants/${encodeURIComponent(tenantId)}/auth-config`)).data;
  }

  async saveTenantAuthConfig(tenantId, payload) {
    return (await this.http.put(`/tenants/${encodeURIComponent(tenantId)}/auth-config`, payload)).data;
  }

  async getTenantQuotas(tenantId) {
    return (await this.http.get(`/tenants/${encodeURIComponent(tenantId)}/quotas`)).data;
  }

  async saveTenantQuotas(tenantId, payload) {
    return (await this.http.put(`/tenants/${encodeURIComponent(tenantId)}/quotas`, payload)).data;
  }

  async listAuthEventsForTenant(params = {}) {
    return this.listAuthEvents(params);
  }

  async inviteUser(id) {
    return (await this.http.post(`/users/${encodeURIComponent(id)}/invite`, {})).data;
  }

  async getTenantStorage(tenantId) { return (await this.http.get(`/tenants/${encodeURIComponent(tenantId)}/storage`)).data; }
  async saveTenantStorage(tenantId, payload) { return (await this.http.put(`/tenants/${encodeURIComponent(tenantId)}/storage`, payload)).data; }
  async testTenantStorage(tenantId, payload) { return (await this.http.post(`/tenants/${encodeURIComponent(tenantId)}/storage/test`, payload)).data; }

  // --- Platform shell / setup hub -----------------------------------------
  async getPlatformOverview() { return (await this.http.get('/platform/overview')).data; }
  async updatePlatformAppGrants(appId, payload) { return (await this.http.patch(`/platform/apps/${encodeURIComponent(appId)}/grants`, payload)).data; }
  async createPlatformAppCredential(appId, payload) { return (await this.http.post(`/platform/apps/${encodeURIComponent(appId)}/credentials`, payload)).data; }
  async rotatePlatformAppCredential(appId, credentialId) { return (await this.http.post(`/platform/apps/${encodeURIComponent(appId)}/credentials/${encodeURIComponent(credentialId)}/rotate`, {})).data; }
  async revokePlatformAppCredential(appId, credentialId) { return (await this.http.post(`/platform/apps/${encodeURIComponent(appId)}/credentials/${encodeURIComponent(credentialId)}/revoke`, {})).data; }
  async createPlatformProviderEndpoint(appId, payload) { return (await this.http.post(`/platform/apps/${encodeURIComponent(appId)}/provider-endpoints`, payload)).data; }
  async updatePlatformProviderEndpoint(appId, endpointId, payload) { return (await this.http.patch(`/platform/apps/${encodeURIComponent(appId)}/provider-endpoints/${encodeURIComponent(endpointId)}`, payload)).data; }
  async deletePlatformProviderEndpoint(appId, endpointId) { return (await this.http.delete(`/platform/apps/${encodeURIComponent(appId)}/provider-endpoints/${encodeURIComponent(endpointId)}`)).data; }
  async createFederationPeer(payload) { return (await this.http.post('/federation/peers', payload)).data; }
  async updateFederationPeer(peerId, payload) { return (await this.http.patch(`/federation/peers/${encodeURIComponent(peerId)}`, payload)).data; }
  async deleteFederationPeer(peerId) { return (await this.http.delete(`/federation/peers/${encodeURIComponent(peerId)}`)).data; }
  async handshakeFederationPeer(peerId) { return (await this.http.post(`/federation/peers/${encodeURIComponent(peerId)}/handshake`, {})).data; }
  async rotateFederationPeerCredential(peerId, payload = {}) { return (await this.http.post(`/federation/peers/${encodeURIComponent(peerId)}/rotate-credential`, payload)).data; }
  async revokeFederationPeerCredential(peerId) { return (await this.http.post(`/federation/peers/${encodeURIComponent(peerId)}/revoke-credential`, {})).data; }
  async callFederationPeer(peerId, payload) { return (await this.http.post(`/federation/peers/${encodeURIComponent(peerId)}/call`, payload)).data; }
  async setPlatformMainApp(appId) { return (await this.http.patch('/platform/main-app', { appId })).data; }
  async getI18nCatalog() { return (await this.http.get('/admin/i18n')).data; }
  async updateI18nLocale(locale, translations) { return (await this.http.patch(`/admin/i18n/${encodeURIComponent(locale)}`, { translations })).data; }

  // --- Scheduled reports ---------------------------------------------------
  async getReportSubscriptionsOverview() { return (await this.http.get('/reports/subscriptions')).data; }
  async createReportSubscription(payload) { return (await this.http.post('/reports/subscriptions', payload)).data; }
  async updateReportSubscription(id, payload) { return (await this.http.patch(`/reports/subscriptions/${encodeURIComponent(id)}`, payload)).data; }
  async deleteReportSubscription(id) { return (await this.http.delete(`/reports/subscriptions/${encodeURIComponent(id)}`)).data; }
  async runReportSubscription(id) { return (await this.http.post(`/reports/subscriptions/${encodeURIComponent(id)}/run`, {})).data; }
  async listReportRuns(params = {}) { return (await this.http.get('/reports/runs', params)).data; }

  // --- Integrations & outbound webhooks ----------------------------------
  async getWebhooksOverview() { return (await this.http.get('/webhooks')).data; }
  async listWebhookSubscriptions() { return (await this.http.get('/webhooks/subscriptions')).data; }
  async createWebhookSubscription(payload) { return (await this.http.post('/webhooks/subscriptions', payload)).data; }
  async updateWebhookSubscription(id, payload) { return (await this.http.patch(`/webhooks/subscriptions/${encodeURIComponent(id)}`, payload)).data; }
  async deleteWebhookSubscription(id) { return (await this.http.delete(`/webhooks/subscriptions/${encodeURIComponent(id)}`)).data; }
  async testWebhookSubscription(id) { return (await this.http.post(`/webhooks/subscriptions/${encodeURIComponent(id)}/test`, {})).data; }
  async listWebhookDeliveries(params = {}) { return (await this.http.get('/webhooks/deliveries', params)).data; }
  async retryWebhookDelivery(id) { return (await this.http.post(`/webhooks/deliveries/${encodeURIComponent(id)}/retry`, {})).data; }
  async listWebhookEvents(params = {}) { return (await this.http.get('/webhooks/events', params)).data; }
  async replayWebhookEvent(eventId, payload = {}) { return (await this.http.post(`/webhooks/events/${encodeURIComponent(eventId)}/replay`, payload)).data; }

  // --- Governance data lifecycle ------------------------------------------
  async getGovernanceLifecycle() { return (await this.http.get('/governance/lifecycle')).data; }
  async updateGovernanceLifecyclePolicy(objectType, payload) { return (await this.http.patch(`/governance/lifecycle/policies/${encodeURIComponent(objectType)}`, payload)).data; }
  async runGovernanceLifecycle(payload = {}) { return (await this.http.post('/governance/lifecycle/run', payload)).data; }
  async restoreGovernanceDrawer(id, payload = {}) { return (await this.http.post(`/governance/lifecycle/drawers/${encodeURIComponent(id)}/restore`, payload)).data; }
  async restoreGovernanceStage1(objectType, id, payload = {}) { return (await this.http.post(`/governance/lifecycle/stage1/${encodeURIComponent(objectType)}/${encodeURIComponent(id)}/restore`, payload)).data; }
  async restoreGovernanceStage2(id, payload = {}) { return (await this.http.post(`/governance/lifecycle/stage2/${encodeURIComponent(id)}/restore`, payload)).data; }
  async requestGovernanceLifecycleApproval(payload) { return (await this.http.post('/governance/lifecycle/approvals', payload)).data; }
  async decideGovernanceLifecycleApproval(id, payload) { return (await this.http.post(`/governance/lifecycle/approvals/${encodeURIComponent(id)}/decision`, payload)).data; }
  async createGovernanceHold(payload) { return (await this.http.post('/governance/lifecycle/holds', payload)).data; }
  async releaseGovernanceHold(id, payload) { return (await this.http.post(`/governance/lifecycle/holds/${encodeURIComponent(id)}/release`, payload)).data; }
  async getGovernanceCompliance(params = {}) { return (await this.http.get('/governance/compliance', params)).data; }
  async updateGovernanceComplianceSettings(payload) { return (await this.http.patch('/governance/compliance/settings', payload)).data; }
  async getGovernanceComplianceTemplates(params = {}) { return (await this.http.get('/governance/compliance/templates', params)).data; }
  async getGovernanceComplianceMappings(params = {}) { return (await this.http.get('/governance/compliance/mappings', params)).data; }
  async listGovernanceObligations(params = {}) { return (await this.http.get('/governance/compliance/obligations', params)).data; }
  async createGovernanceObligation(payload) { return (await this.http.post('/governance/compliance/obligations', payload)).data; }
  async updateGovernanceObligation(id, payload) { return (await this.http.patch(`/governance/compliance/obligations/${encodeURIComponent(id)}`, payload)).data; }
  async deleteGovernanceObligation(id) { return (await this.http.delete(`/governance/compliance/obligations/${encodeURIComponent(id)}`)).data; }
  async getGovernanceObligationClocks(id, params = {}) { return (await this.http.get(`/governance/compliance/obligations/${encodeURIComponent(id)}/clocks`, params)).data; }
  async acknowledgeGovernanceObligation(id, payload) { return (await this.http.post(`/governance/compliance/obligations/${encodeURIComponent(id)}/acknowledge`, payload)).data; }
  async getGovernanceManagementReviewPack(id) { return (await this.http.get(`/governance/compliance/services/${encodeURIComponent(id)}/management-review-pack`)).data; }
  async downloadGovernanceManagementReviewPack(id) { return this.http.download(`/governance/compliance/services/${encodeURIComponent(id)}/management-review-pack/pdf`); }
  async migrateGovernanceAssessment2022(id, payload = {}) { return (await this.http.post(`/governance/compliance/assessments/${encodeURIComponent(id)}/migrate-2022`, payload)).data; }
  async createGovernanceComplianceTemplate(payload) { return (await this.http.post('/governance/compliance/templates', payload)).data; }
  async createGovernanceComplianceTemplateVersion(id, payload) { return (await this.http.post(`/governance/compliance/templates/${encodeURIComponent(id)}/versions`, payload)).data; }
  async listGovernanceAssessments(params = {}) { return (await this.http.get('/governance/compliance/assessments', params)).data; }
  async createGovernanceAssessment(payload) { return (await this.http.post('/governance/compliance/assessments', payload)).data; }
  async getGovernanceAssessment(id) { return (await this.http.get(`/governance/compliance/assessments/${encodeURIComponent(id)}`)).data; }
  async saveGovernanceAssessmentAnswers(id, answers) { return (await this.http.patch(`/governance/compliance/assessments/${encodeURIComponent(id)}/answers`, { answers })).data; }
  async submitGovernanceAssessment(id) { return (await this.http.post(`/governance/compliance/assessments/${encodeURIComponent(id)}/submit`, {})).data; }
  async reviewGovernanceAssessment(id, payload) { return (await this.http.post(`/governance/compliance/assessments/${encodeURIComponent(id)}/review`, payload)).data; }
  async withdrawGovernanceAssessment(id, payload = {}) { return (await this.http.post(`/governance/compliance/assessments/${encodeURIComponent(id)}/withdraw`, payload)).data; }
  async extendGovernanceAssessment(id, payload) { return (await this.http.post(`/governance/compliance/assessments/${encodeURIComponent(id)}/extend`, payload)).data; }
  async assignGovernanceAssessment(id, payload) { return (await this.http.post(`/governance/compliance/assessments/${encodeURIComponent(id)}/assign`, payload)).data; }
  async uploadGovernanceAssessmentEvidence(id, file, title = '') {
    const fd = new FormData();
    if (title) fd.append('title', title);
    fd.append('file', file, file.name || 'evidence');
    return (await this.http.upload(`/governance/compliance/assessments/${encodeURIComponent(id)}/evidence`, fd)).data;
  }
  async listGovernanceFindings(params = {}) { return (await this.http.get('/governance/compliance/findings', params)).data; }
  async createGovernanceFinding(payload) { return (await this.http.post('/governance/compliance/findings', payload)).data; }
  async updateGovernanceFinding(id, payload) { return (await this.http.patch(`/governance/compliance/findings/${encodeURIComponent(id)}`, payload)).data; }
  async createGovernanceFindingImprovement(id) { return (await this.http.post(`/governance/compliance/findings/${encodeURIComponent(id)}/improvement-action`, {})).data; }
  async createGovernanceFindingTask(id, payload = {}) { return (await this.http.post(`/governance/compliance/findings/${encodeURIComponent(id)}/task`, payload)).data; }
  async listGovernanceSchedules() { return (await this.http.get('/governance/compliance/schedules')).data; }
  async createGovernanceSchedule(payload) { return (await this.http.post('/governance/compliance/schedules', payload)).data; }
  async updateGovernanceSchedule(id, payload) { return (await this.http.patch(`/governance/compliance/schedules/${encodeURIComponent(id)}`, payload)).data; }
  async runGovernanceSchedules() { return (await this.http.post('/governance/compliance/schedules/run', {})).data; }
  async getGovernanceSchedulePresets() { return (await this.http.get('/governance/compliance/schedules/presets')).data; }
  async applyGovernanceSchedulePreset(id, payload) { return (await this.http.post(`/governance/compliance/schedules/presets/${encodeURIComponent(id)}/apply`, payload)).data; }
  async getGovernanceServiceDossiers() { return (await this.http.get('/governance/compliance/services')).data; }
  async getGovernanceServiceDossier(id) { return (await this.http.get(`/governance/compliance/services/${encodeURIComponent(id)}`)).data; }
  async getGovernanceEvidenceManifest(id) { return (await this.http.get(`/governance/compliance/evidence/${encodeURIComponent(id)}`)).data; }
  async downloadGovernanceEvidenceBundle(id) { return this.http.download(`/governance/compliance/evidence/${encodeURIComponent(id)}/bundle`); }
  async getGovernanceAudit(params = {}) { return (await this.http.get('/governance/compliance/audit', params)).data; }
  async getGovernanceAuditLedger(params = {}) { return (await this.http.get('/governance/audit', params)).data; }
  async downloadGovernanceAuditExport(params = {}) { return this.http.download(`/governance/audit/export${Object.keys(params).length ? `?${new URLSearchParams(params).toString()}` : ''}`); }

  // --- Data-driven form templates ----------------------------------------
  async getForm(name, { fresh = false } = {}) {
    if (!fresh && this.formCache.has(name)) {
      return this.formCache.get(name);
    }
    const template = (await this.http.get(`/meta/forms/${encodeURIComponent(name)}`)).data;
    this.formCache.set(name, template);
    return template;
  }

  // --- Incidents ----------------------------------------------------------
  async listTickets(params = {}) {
    return this.http.get('/tickets', params);
  }

  async getTicket(id) {
    return (await this.http.get(`/tickets/${encodeURIComponent(id)}`)).data;
  }

  async createTicket(payload) {
    return (await this.http.post('/tickets', payload)).data;
  }

  async updateTicket(id, payload) {
    return (await this.http.patch(`/tickets/${encodeURIComponent(id)}`, payload)).data;
  }

  async addComment(id, payload) {
    return (await this.http.post(`/tickets/${encodeURIComponent(id)}/comments`, payload)).data;
  }

  async getMajorIncident(ticketId) {
    return (await this.http.get(`/tickets/${encodeURIComponent(ticketId)}/major-incident`)).data;
  }

  async declareMajorIncident(ticketId, payload = {}) {
    return (await this.http.post(`/tickets/${encodeURIComponent(ticketId)}/major-incident/declare`, payload)).data;
  }

  async undeclareMajorIncident(ticketId) {
    return (await this.http.post(`/tickets/${encodeURIComponent(ticketId)}/major-incident/undeclare`, {})).data;
  }

  async updateMajorIncident(ticketId, payload) {
    return (await this.http.patch(`/tickets/${encodeURIComponent(ticketId)}/major-incident`, payload)).data;
  }

  async addMajorIncidentUpdate(ticketId, payload) {
    return (await this.http.post(`/tickets/${encodeURIComponent(ticketId)}/major-incident/updates`, payload)).data;
  }

  async linkMajorIncidentChild(ticketId, childTicketId) {
    return (await this.http.post(`/tickets/${encodeURIComponent(ticketId)}/major-incident/children`, { ticketId: childTicketId })).data;
  }

  async unlinkMajorIncidentChild(ticketId, childTicketId) {
    return (await this.http.delete(`/tickets/${encodeURIComponent(ticketId)}/major-incident/children/${encodeURIComponent(childTicketId)}`)).data;
  }

  async getDashboard() {
    return (await this.http.get('/tickets/dashboard')).data;
  }

  // --- Configuration items (assets / CMDB) --------------------------------
  async listAssets() {
    return this.http.get('/assets');
  }

  async getAsset(id) {
    return (await this.http.get(`/assets/${encodeURIComponent(id)}`)).data;
  }

  async createAsset(payload) {
    return (await this.http.post('/assets', payload)).data;
  }

  async updateAsset(id, payload) {
    return (await this.http.patch(`/assets/${encodeURIComponent(id)}`, payload)).data;
  }

  async decommissionAsset(id, payload) {
    return (await this.http.post(`/assets/${encodeURIComponent(id)}/decommission`, payload)).data;
  }

  async reactivateAsset(id) {
    return (await this.http.post(`/assets/${encodeURIComponent(id)}/reactivate`, {})).data;
  }

  // --- Change management --------------------------------------------------
  async listChanges(params = {}) {
    return (await this.http.get('/changes', params)).data;
  }

  async getChange(id) {
    return (await this.http.get(`/changes/${encodeURIComponent(id)}`)).data;
  }

  async createChange(payload) {
    return (await this.http.post('/changes', payload)).data;
  }

  async updateChange(id, payload) {
    return (await this.http.patch(`/changes/${encodeURIComponent(id)}`, payload)).data;
  }

  async submitChange(id) {
    return (await this.http.post(`/changes/${encodeURIComponent(id)}/submit`, {})).data;
  }

  async approveChange(id, payload = {}) {
    return (await this.http.post(`/changes/${encodeURIComponent(id)}/approve`, payload)).data;
  }

  async rejectChange(id, payload) {
    return (await this.http.post(`/changes/${encodeURIComponent(id)}/reject`, payload)).data;
  }

  async startChange(id) {
    return (await this.http.post(`/changes/${encodeURIComponent(id)}/start`, {})).data;
  }

  async completeChange(id, payload) {
    return (await this.http.post(`/changes/${encodeURIComponent(id)}/complete`, payload)).data;
  }

  async cancelChange(id, payload) {
    return (await this.http.post(`/changes/${encodeURIComponent(id)}/cancel`, payload)).data;
  }

  // --- Change templates & calendar windows --------------------------------
  async listChangeTemplates(includeInactive = false) {
    return (await this.http.get('/change-templates', includeInactive ? { includeInactive: '1' } : {})).data;
  }
  async createChangeTemplate(payload) { return (await this.http.post('/change-templates', payload)).data; }
  async updateChangeTemplate(id, payload) { return (await this.http.patch(`/change-templates/${encodeURIComponent(id)}`, payload)).data; }
  async deactivateChangeTemplate(id) { return (await this.http.delete(`/change-templates/${encodeURIComponent(id)}`)).data; }
  async listCalendarWindows(params = {}) { return (await this.http.get('/change-calendar/windows', params)).data; }
  async createCalendarWindow(payload) { return (await this.http.post('/change-calendar/windows', payload)).data; }
  async updateCalendarWindow(id, payload) { return (await this.http.patch(`/change-calendar/windows/${encodeURIComponent(id)}`, payload)).data; }
  async deleteCalendarWindow(id) { return (await this.http.delete(`/change-calendar/windows/${encodeURIComponent(id)}`)).data; }

  // --- Releases & deployment management -----------------------------------
  async listReleases(params = {}) { return (await this.http.get('/releases', params)).data; }
  async getRelease(id) { return (await this.http.get(`/releases/${encodeURIComponent(id)}`)).data; }
  async createRelease(payload) { return (await this.http.post('/releases', payload)).data; }
  async updateRelease(id, payload) { return (await this.http.patch(`/releases/${encodeURIComponent(id)}`, payload)).data; }
  async markReleaseReady(id) { return (await this.http.post(`/releases/${encodeURIComponent(id)}/ready`, {})).data; }
  async startRelease(id) { return (await this.http.post(`/releases/${encodeURIComponent(id)}/start`, {})).data; }
  async recordReleaseOutcome(id, payload) { return (await this.http.post(`/releases/${encodeURIComponent(id)}/outcome`, payload)).data; }
  async cancelRelease(id, payload) { return (await this.http.post(`/releases/${encodeURIComponent(id)}/cancel`, payload)).data; }

  // --- Feedback, PIRs and continual improvement ---------------------------
  async listFeedback(params = {}) { return (await this.http.get('/feedback', params)).data; }
  async getFeedback(token) { return (await this.http.get(`/feedback/${encodeURIComponent(token)}`)).data; }
  async submitFeedback(token, payload) { return (await this.http.post(`/feedback/${encodeURIComponent(token)}`, payload)).data; }
  async listPirs() { return (await this.http.get('/pirs')).data; }
  async getPir(id) { return (await this.http.get(`/pirs/${encodeURIComponent(id)}`)).data; }
  async createPir(payload) { return (await this.http.post('/pirs', payload)).data; }
  async updatePir(id, payload) { return (await this.http.patch(`/pirs/${encodeURIComponent(id)}`, payload)).data; }
  async listImprovementActions(params = {}) { return (await this.http.get('/improvement-actions', params)).data; }
  async createImprovementAction(payload) { return (await this.http.post('/improvement-actions', payload)).data; }
  async updateImprovementAction(id, payload) { return (await this.http.patch(`/improvement-actions/${encodeURIComponent(id)}`, payload)).data; }
  async deleteImprovementAction(id) { return (await this.http.delete(`/improvement-actions/${encodeURIComponent(id)}`)).data; }

  // --- Saved cross-entity views --------------------------------------------
  async listViews() { return (await this.http.get('/views')).data; }
  async getView(id) { return (await this.http.get(`/views/${encodeURIComponent(id)}`)).data; }
  async getViewResults(id) { return (await this.http.get(`/views/${encodeURIComponent(id)}/results`)).data; }
  async createView(payload) { return (await this.http.post('/views', payload)).data; }
  async updateView(id, payload) { return (await this.http.patch(`/views/${encodeURIComponent(id)}`, payload)).data; }
  async deleteView(id) { return (await this.http.delete(`/views/${encodeURIComponent(id)}`)).data; }
  async setDefaultView(id, isDefault = true) { return (await this.http.post(`/views/${encodeURIComponent(id)}/default`, { default: isDefault })).data; }

  // --- Customers, contacts, sites and contracts ---------------------------
  async listCustomerOrganisations() { return (await this.http.get('/customers/organisations')).data; }
  async createCustomerOrganisation(payload) { return (await this.http.post('/customers/organisations', payload)).data; }
  async updateCustomerOrganisation(id, payload) { return (await this.http.patch(`/customers/organisations/${encodeURIComponent(id)}`, payload)).data; }
  async listCustomerContacts() { return (await this.http.get('/customers/contacts')).data; }
  async createCustomerContact(payload) { return (await this.http.post('/customers/contacts', payload)).data; }
  async updateCustomerContact(id, payload) { return (await this.http.patch(`/customers/contacts/${encodeURIComponent(id)}`, payload)).data; }
  async listCustomerSites() { return (await this.http.get('/customers/sites')).data; }
  async createCustomerSite(payload) { return (await this.http.post('/customers/sites', payload)).data; }
  async updateCustomerSite(id, payload) { return (await this.http.patch(`/customers/sites/${encodeURIComponent(id)}`, payload)).data; }
  async listContracts() { return (await this.http.get('/customers/contracts')).data; }
  async createContract(payload) { return (await this.http.post('/customers/contracts', payload)).data; }
  async updateContract(id, payload) { return (await this.http.patch(`/customers/contracts/${encodeURIComponent(id)}`, payload)).data; }

  // --- Support groups -----------------------------------------------------
  async listGroups() {
    return this.http.get('/groups');
  }

  async createGroup(payload) {
    return (await this.http.post('/groups', payload)).data;
  }

  async updateGroup(id, payload) {
    return (await this.http.patch(`/groups/${encodeURIComponent(id)}`, payload)).data;
  }

  async deactivateGroup(id) {
    return (await this.http.delete(`/groups/${encodeURIComponent(id)}`)).data;
  }

  // --- Users ---------------------------------------------------------------
  async lookupContacts(query) {
    return this.http.get('/users/lookup', { search: query });
  }
  async getContact(id) {
    return (await this.http.get(`/users/${encodeURIComponent(id)}/contact`)).data;
  }
  async listUsers() {
    return this.http.get('/users');
  }

  async createUser(payload) {
    return (await this.http.post('/users', payload)).data;
  }

  async updateUser(id, payload) {
    return (await this.http.patch(`/users/${encodeURIComponent(id)}`, payload)).data;
  }

  async deactivateUser(id) {
    return (await this.http.delete(`/users/${encodeURIComponent(id)}`)).data;
  }

  // --- API tokens ----------------------------------------------------------
  async listUserTokens(id) {
    return this.http.get(`/users/${encodeURIComponent(id)}/tokens`);
  }

  async createUserToken(id, payload) {
    return (await this.http.post(`/users/${encodeURIComponent(id)}/tokens`, payload)).data;
  }

  async revokeUserToken(id, tokenId) {
    return (await this.http.delete(`/users/${encodeURIComponent(id)}/tokens/${encodeURIComponent(tokenId)}`)).data;
  }

  // --- Directory (LDAP / AD) ------------------------------------------------
  async getTenantDirectory(tenantId) {
    return (await this.http.get(`/tenants/${encodeURIComponent(tenantId)}/directory`)).data;
  }

  async saveTenantDirectory(tenantId, payload) {
    return (await this.http.put(`/tenants/${encodeURIComponent(tenantId)}/directory`, payload)).data;
  }
  async testTenantDirectory(tenantId, payload = null) {
    return (await this.http.post(`/tenants/${encodeURIComponent(tenantId)}/directory/test`, payload || {})).data;
  }
  async syncTenantDirectoryGroups(tenantId) {
    return (await this.http.post(`/tenants/${encodeURIComponent(tenantId)}/directory/sync-groups`, {})).data;
  }
  async switchTenantAuthBackend(tenantId, payload) {
    return (await this.http.post(`/tenants/${encodeURIComponent(tenantId)}/directory/backend`, payload)).data;
  }
  async saveTenantDirectoryRoleMappings(tenantId, roleMappings) {
    return (await this.http.put(`/tenants/${encodeURIComponent(tenantId)}/directory/role-mappings`, { roleMappings })).data;
  }

  async searchDirectoryUsers(query) {
    return this.http.get('/directory/users', { search: query });
  }

  // --- Mail queues & agents -------------------------------------------------
  async listMailQueues() {
    return this.http.get('/mail-queues');
  }

  async createMailQueue(payload) {
    return (await this.http.post('/mail-queues', payload)).data;
  }

  async updateMailQueue(id, payload) {
    return (await this.http.patch(`/mail-queues/${encodeURIComponent(id)}`, payload)).data;
  }

  async exportMailAccounts(format = 'csv') {
    return this.http.download(`/mail-accounts/export?format=${encodeURIComponent(format)}`);
  }

  async importMailAccounts(file) {
    const fd = new FormData();
    fd.append('file', file, file.name || 'mail-accounts.csv');
    return (await this.http.upload('/mail-accounts/import', fd)).data;
  }

  async listMailAgents() {
    return this.http.get('/mail-agents');
  }

  async getMailAgentSetup(profile = 'core') {
    return (await this.http.get('/mail-agent/setup', { profile })).data;
  }

  async getNotificationSettings() {
    return (await this.http.get('/notifications/settings')).data;
  }

  async updateNotificationSettings(payload) {
    return (await this.http.patch('/notifications/settings', payload)).data;
  }

  async listSupportQueues() {
    return (await this.http.get('/support-queues')).data;
  }

  async updateSupportQueue(id, payload) {
    return (await this.http.patch(`/support-queues/${encodeURIComponent(id)}`, payload)).data;
  }

  // --- Routing rules -------------------------------------------------------
  async listRoutingRules() {
    return this.http.get('/routing-rules');
  }

  async createRoutingRule(payload) {
    return (await this.http.post('/routing-rules', payload)).data;
  }

  async updateRoutingRule(id, payload) {
    return (await this.http.patch(`/routing-rules/${encodeURIComponent(id)}`, payload)).data;
  }

  async deleteRoutingRule(id) {
    return (await this.http.delete(`/routing-rules/${encodeURIComponent(id)}`)).data;
  }

  async testRouting(payload) {
    return (await this.http.post('/routing-rules/test', payload)).data;
  }

  // --- Tenants -------------------------------------------------------------
  async listTenants() {
    return this.http.get('/tenants');
  }

  async createTenant(payload) {
    return (await this.http.post('/tenants', payload)).data;
  }

  async updateTenant(id, payload) {
    return (await this.http.patch(`/tenants/${encodeURIComponent(id)}`, payload)).data;
  }
  async createDemoTenant() {
    return (await this.http.post('/tenants/demo', {})).data;
  }
  async deleteTenant(id, payload) {
    return (await this.http.post(`/tenants/${encodeURIComponent(id)}/delete`, payload)).data;
  }
  async exportTenant(id, params = {}) {
    return (await this.http.get(`/tenants/${encodeURIComponent(id)}/export`, params)).data;
  }
  async importTenant(id, payload) {
    return (await this.http.post(`/tenants/${encodeURIComponent(id)}/import`, payload)).data;
  }
  async cloneTenant(payload) {
    return (await this.http.post('/tenants/clone', payload)).data;
  }
  async backupTenant(id) {
    return (await this.http.post(`/tenants/${encodeURIComponent(id)}/backup`, {})).data;
  }
  async restoreTenant(packageData, options = {}) {
    return (await this.http.post('/control/tenants/restore', { package: packageData, options })).data;
  }

  // --- Personal notification inbox ----------------------------------------
  async listMyNotifications(params = {}) {
    return (await this.http.get('/me/notifications', params)).data;
  }

  async markMyNotificationRead(id) {
    return (await this.http.post(`/me/notifications/${encodeURIComponent(id)}/read`, {})).data;
  }

  async markAllMyNotificationsRead() {
    return (await this.http.post('/me/notifications/read-all', {})).data;
  }

  // --- Email outbox --------------------------------------------------------
  async listNotifications(params = {}) {
    return this.http.get('/notifications', params);
  }

  async retryNotification(id) {
    return (await this.http.post(`/notifications/${encodeURIComponent(id)}/retry`, {})).data;
  }

  // --- Problems ------------------------------------------------------------
  async listProblems(params = {}) { return (await this.http.get('/problems', params)).data; }
  async getProblem(id) { return (await this.http.get(`/problems/${encodeURIComponent(id)}`)).data; }
  async createProblem(payload) { return (await this.http.post('/problems', payload)).data; }
  async updateProblem(id, payload) { return (await this.http.patch(`/problems/${encodeURIComponent(id)}`, payload)).data; }
  async transitionProblem(id, payload) { return (await this.http.post(`/problems/${encodeURIComponent(id)}/transition`, payload)).data; }

  // --- Service catalogue ---------------------------------------------------
  async getServiceCatalog(params = {}, manage = false) {
    return (await this.http.get('/service-catalog', { ...params, ...(manage ? { manage: '1' } : {}) })).data;
  }
  async createServiceCatalogItem(payload) { return (await this.http.post('/service-catalog', payload)).data; }
  async updateServiceCatalogItem(id, payload) { return (await this.http.patch(`/service-catalog/${encodeURIComponent(id)}`, payload)).data; }
  async deactivateServiceCatalogItem(id) { return (await this.http.delete(`/service-catalog/${encodeURIComponent(id)}`)).data; }

  // --- Service requests ----------------------------------------------------
  async listServiceRequests(params = {}) { return (await this.http.get('/service-requests', params)).data; }
  async getServiceRequest(id) { return (await this.http.get(`/service-requests/${encodeURIComponent(id)}`)).data; }
  async createServiceRequest(payload) { return (await this.http.post('/service-requests', payload)).data; }
  async actionServiceRequest(id, payload) { return (await this.http.post(`/service-requests/${encodeURIComponent(id)}/action`, payload)).data; }

  // --- Work Plaza self-service portal (plugin app) --------------------------
  async getPlazaOverview() { return (await this.http.get('/plaza/overview')).data; }
  async listPlazaCategories() { return (await this.http.get('/plaza/categories')).data; }
  async listPlazaCis(params = {}) { return (await this.http.get('/plaza/cis', params)).data; }
  async listPlazaCatalogue(params = {}) { return (await this.http.get('/plaza/catalogue', params)).data; }
  async getPlazaCatalogueItem(id) { return (await this.http.get(`/plaza/catalogue/${encodeURIComponent(id)}`)).data; }
  async listPlazaRequests() { return (await this.http.get('/plaza/requests')).data; }
  async getPlazaRequest(id) { return (await this.http.get(`/plaza/requests/${encodeURIComponent(id)}`)).data; }
  async createPlazaRequest(payload) { return (await this.http.post('/plaza/requests', payload)).data; }
  async actionPlazaRequest(id, payload) { return (await this.http.post(`/plaza/requests/${encodeURIComponent(id)}/action`, payload)).data; }
  async messagePlazaRequest(id, payload) { return (await this.http.post(`/plaza/requests/${encodeURIComponent(id)}/messages`, payload)).data; }
  async listPlazaIncidents() { return (await this.http.get('/plaza/incidents')).data; }
  async getPlazaIncident(id) { return (await this.http.get(`/plaza/incidents/${encodeURIComponent(id)}`)).data; }
  async replyPlazaIncident(id, payload) { return (await this.http.post(`/plaza/incidents/${encodeURIComponent(id)}/replies`, payload)).data; }
  async listPlazaApprovals() { return (await this.http.get('/plaza/approvals')).data; }
  async decidePlazaApproval(id, payload) { return (await this.http.post(`/plaza/approvals/${encodeURIComponent(id)}/decision`, payload)).data; }
  async listPlazaProducts(params = {}) { return (await this.http.get('/plaza/products', params)).data; }
  async removePlazaProduct(id, payload = {}) { return (await this.http.post(`/plaza/products/${encodeURIComponent(id)}/removal`, payload)).data; }
  async updatePlazaProduct(id, payload) { return (await this.http.patch(`/plaza/products/${encodeURIComponent(id)}`, payload)).data; }
  async listPlazaFeedback() { return (await this.http.get('/plaza/feedback')).data; }
  async listPlazaHelp(params = {}) { return (await this.http.get('/plaza/help', params)).data; }
  async getPlazaHelp(id) { return (await this.http.get(`/plaza/help/${encodeURIComponent(id)}`)).data; }

  // --- Knowledge -----------------------------------------------------------
  async listKnowledge(params = {}) { return (await this.http.get('/knowledge', params)).data; }
  async getKnowledge(id) { return (await this.http.get(`/knowledge/${encodeURIComponent(id)}`)).data; }
  async createKnowledge(payload) { return (await this.http.post('/knowledge', payload)).data; }
  async updateKnowledge(id, payload) { return (await this.http.patch(`/knowledge/${encodeURIComponent(id)}`, payload)).data; }
  async actionKnowledge(id, payload) { return (await this.http.post(`/knowledge/${encodeURIComponent(id)}/action`, payload)).data; }
  async getKnowledgeSuggestions(params = {}) { return (await this.http.get('/knowledge/suggestions', params)).data; }
  async submitKnowledgeFeedback(id, payload) { return (await this.http.post(`/knowledge/${encodeURIComponent(id)}/feedback`, payload)).data; }
  async getKnowledgeFeedback(id) { return (await this.http.get(`/knowledge/${encodeURIComponent(id)}/feedback`)).data; }
  async listKnowledgeVersions(id) { return (await this.http.get(`/knowledge/${encodeURIComponent(id)}/versions`)).data; }
  async restoreKnowledgeVersion(id, version) { return (await this.http.post(`/knowledge/${encodeURIComponent(id)}/versions/${encodeURIComponent(version)}/restore`, {})).data; }
  async getPublicKnowledgeFeedback(token) { return (await this.http.get(`/public/knowledge-feedback/${encodeURIComponent(token)}`)).data; }
  async submitPublicKnowledgeFeedback(token, payload) { return (await this.http.post(`/public/knowledge-feedback/${encodeURIComponent(token)}`, payload)).data; }

  // --- Projects, work items, sprints and standups --------------------------
  async listProjects(params = {}) { return (await this.http.get('/projects', params)).data; }
  async getProject(id) { return (await this.http.get(`/projects/${encodeURIComponent(id)}`)).data; }
  async createProject(payload) { return (await this.http.post('/projects', payload)).data; }
  async updateProject(id, payload) { return (await this.http.patch(`/projects/${encodeURIComponent(id)}`, payload)).data; }
  async archiveProject(id) { return (await this.http.post(`/projects/${encodeURIComponent(id)}/archive`, {})).data; }
  async restoreProject(id) { return (await this.http.post(`/projects/${encodeURIComponent(id)}/restore`, {})).data; }
  async getProjectAccess(id) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/access`)).data; }
  async updateProjectAccess(id, payload) { return (await this.http.patch(`/projects/${encodeURIComponent(id)}/access`, payload)).data; }
  async getProjectForecast(id) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/forecast`)).data; }
  async getProjectForecastSeries(id, params = {}) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/forecast-series`, params)).data; }
  async getProjectBoard(id) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/board`)).data; }
  async getProjectBacklog(id) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/backlog`)).data; }
  async listWorkItems(params = {}) { return (await this.http.get('/work-items', params)).data; }
  async createWorkItem(projectId, payload) { return (await this.http.post(`/projects/${encodeURIComponent(projectId)}/work-items`, payload)).data; }
  async getWorkItem(id) { return (await this.http.get(`/work-items/${encodeURIComponent(id)}`)).data; }
  async updateWorkItem(id, payload) { return (await this.http.patch(`/work-items/${encodeURIComponent(id)}`, payload)).data; }
  async moveWorkItem(id, payload) { return (await this.http.post(`/work-items/${encodeURIComponent(id)}/move`, payload)).data; }
  async addWorkItemComment(id, payload) { return (await this.http.post(`/work-items/${encodeURIComponent(id)}/comments`, payload)).data; }
  async deleteWorkItem(id) { return (await this.http.delete(`/work-items/${encodeURIComponent(id)}`)).data; }
  async listProjectSprints(id) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/sprints`)).data; }
  async getPlanning(id) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/planning`)).data; }
  async createSprint(projectId, payload) { return (await this.http.post(`/projects/${encodeURIComponent(projectId)}/sprints`, payload)).data; }
  async updateSprint(id, payload) { return (await this.http.patch(`/sprints/${encodeURIComponent(id)}`, payload)).data; }
  async startSprint(id) { return (await this.http.post(`/sprints/${encodeURIComponent(id)}/start`, {})).data; }
  async completeSprint(id, payload) { return (await this.http.post(`/sprints/${encodeURIComponent(id)}/complete`, payload)).data; }
  async getSprintReview(id) { return (await this.http.get(`/sprints/${encodeURIComponent(id)}/review`)).data; }
  async getSprintBurndown(id, params = {}) { return (await this.http.get(`/sprints/${encodeURIComponent(id)}/burndown`, params)).data; }
  async deleteSprint(id) { return (await this.http.delete(`/sprints/${encodeURIComponent(id)}`)).data; }
  async getStandupBoard(id, params = {}) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/standup`, params)).data; }
  async saveStandup(id, payload) { return (await this.http.post(`/projects/${encodeURIComponent(id)}/standup`, payload)).data; }
  async setStandupOrder(id, payload) { return (await this.http.post(`/projects/${encodeURIComponent(id)}/standup/order`, payload)).data; }
  async standupSession(id, payload) { return (await this.http.post(`/projects/${encodeURIComponent(id)}/standup/session`, payload)).data; }
  async getCeremonies(id, params = {}) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/ceremonies`, params)).data; }
  async ceremonyAction(id, ceremonyId, payload) { return (await this.http.post(`/projects/${encodeURIComponent(id)}/ceremonies/${encodeURIComponent(ceremonyId)}`, payload)).data; }
  async getCeremonyRecords(id, params = {}) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/ceremonies/records`, params)).data; }
  async getCeremonyRecord(id, recordId) { return (await this.http.get(`/projects/${encodeURIComponent(id)}/ceremonies/records/${encodeURIComponent(recordId)}`)).data; }
  async getRoadmap(params = {}) { return (await this.http.get('/projects/roadmap', params)).data; }
  async getPortfolioReport(params = {}) { return (await this.http.get('/projects/report', params)).data; }
  async getPrince2Governance(projectId) { return (await this.http.get(`/projects/${encodeURIComponent(projectId)}/prince2`)).data; }
  async updatePrince2Settings(projectId, payload) { return (await this.http.patch(`/projects/${encodeURIComponent(projectId)}/prince2`, payload)).data; }
  async createPrince2Product(projectId, payload) { return (await this.http.post(`/projects/${encodeURIComponent(projectId)}/prince2/products`, payload)).data; }
  async updatePrince2Product(projectId, productId, payload) { return (await this.http.patch(`/projects/${encodeURIComponent(projectId)}/prince2/products/${encodeURIComponent(productId)}`, payload)).data; }
  async deletePrince2Product(projectId, productId) { return (await this.http.delete(`/projects/${encodeURIComponent(projectId)}/prince2/products/${encodeURIComponent(productId)}`)).data; }
  async createPrince2RegisterEntry(projectId, payload) { return (await this.http.post(`/projects/${encodeURIComponent(projectId)}/prince2/registers`, payload)).data; }
  async updatePrince2RegisterEntry(projectId, registerId, payload) { return (await this.http.patch(`/projects/${encodeURIComponent(projectId)}/prince2/registers/${encodeURIComponent(registerId)}`, payload)).data; }
  async deletePrince2RegisterEntry(projectId, registerId) { return (await this.http.delete(`/projects/${encodeURIComponent(projectId)}/prince2/registers/${encodeURIComponent(registerId)}`)).data; }
  async createPrince2Decision(projectId, payload) { return (await this.http.post(`/projects/${encodeURIComponent(projectId)}/prince2/decisions`, payload)).data; }
  async decidePrince2Decision(projectId, decisionId, payload) { return (await this.http.post(`/projects/${encodeURIComponent(projectId)}/prince2/decisions/${encodeURIComponent(decisionId)}/decide`, payload)).data; }

  // --- SLA calendars, policy and alerts -----------------------------------
  async listSlaCalendars(params = {}) { return (await this.http.get('/sla-calendars', params)).data; }
  async createSlaCalendar(payload) { return (await this.http.post('/sla-calendars', payload)).data; }
  async updateSlaCalendar(id, payload) { return (await this.http.patch(`/sla-calendars/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSlaCalendar(id) { return (await this.http.delete(`/sla-calendars/${encodeURIComponent(id)}`)).data; }
  async getSlaPolicy() { return (await this.http.get('/sla-policy')).data; }
  async updateSlaPolicy(payload) { return (await this.http.patch('/sla-policy', payload)).data; }
  async listSlaAlerts(params = {}) { return (await this.http.get('/sla-alerts', params)).data; }

  // --- Reporting, SLA levels, categories, change calendar ------------------
  async getServiceOwnerReport(serviceId = '') { return (await this.http.get('/reports/service-owner', serviceId ? { serviceId } : {})).data; }

  // --- Reporting read models / KPI reports --------------------------------
  async getReportDefinitions() { return (await this.http.get('/reports/definitions')).data; }
  async getKpiReport(params = {}) { return (await this.http.get('/reports/kpis', params)).data; }
  kpiReportExportUrl(params = {}) { return this.http.buildUrl('/reports/kpis/export', { ...params, format: 'csv' }); }
  async listWorkspacePlugins() { return (await this.http.get('/workspace/plugins')).data; }
  async updateWorkspacePlugin(id, enabled) { return (await this.http.patch(`/workspace/plugins/${encodeURIComponent(id)}`, { enabled })).data; }
  async listServiceProfiles() { return (await this.http.get('/services')).data; }
  async getServiceProfile(id) { return (await this.http.get(`/services/${encodeURIComponent(id)}/profile`)).data; }
  async getOperationsDashboard() { return (await this.http.get('/operations/dashboard')).data; }
  async listSlaLevels() { return (await this.http.get('/sla-levels')).data; }
  async updateSlaLevel(id, payload) { return (await this.http.patch(`/sla-levels/${encodeURIComponent(id)}`, payload)).data; }
  async listCategories(objectType) { return (await this.http.get('/categories', { objectType })).data; }
  async createCategory(payload) { return (await this.http.post('/categories', payload)).data; }
  async updateCategory(id, payload) { return (await this.http.patch(`/categories/${encodeURIComponent(id)}`, payload)).data; }
  async deactivateCategory(id) { return (await this.http.delete(`/categories/${encodeURIComponent(id)}`)).data; }
  async getDataAdminCatalog(params = {}) { return (await this.http.get('/data-admin/catalog', params)).data; }
  async listDataLists(listKey) { return (await this.http.get('/lists', { listKey })).data; }
  async createDataListEntry(payload) { return (await this.http.post('/lists', payload)).data; }
  async updateDataListEntry(listKey, id, payload) { return (await this.http.patch(`/lists/${encodeURIComponent(listKey)}/${encodeURIComponent(id)}`, payload)).data; }
  async deactivateDataListEntry(listKey, id) { return (await this.http.delete(`/lists/${encodeURIComponent(listKey)}/${encodeURIComponent(id)}`)).data; }

  // --- Data management approval workflow --------------------------------
  async listDataChanges() { return (await this.http.get('/data-changes')).data; }
  async getDataManagementLog() { return (await this.http.get('/data-management-log')).data; }
  async approveDataChange(id, payload = {}) { return (await this.http.post(`/data-changes/${encodeURIComponent(id)}/approve`, payload)).data; }
  async rejectDataChange(id, payload = {}) { return (await this.http.post(`/data-changes/${encodeURIComponent(id)}/reject`, payload)).data; }
  async getChangeCalendar(from, to) { return (await this.http.get('/changes/calendar', { from, to })).data; }

  // --- Attachments ---------------------------------------------------------
  async listAttachments(entityType, entityId) { return (await this.http.get('/attachments', { entityType, entityId })).data; }
  async uploadAttachment(entityType, entityId, file, description = '') {
    const fd = new FormData();
    fd.append('entityType', entityType);
    fd.append('entityId', entityId);
    if (description) fd.append('description', description);
    fd.append('file', file, file.name || 'attachment');
    return (await this.http.upload('/attachments', fd)).data;
  }
  async deleteAttachment(id) { return (await this.http.delete(`/attachments/${encodeURIComponent(id)}`)).data; }
  async downloadAttachment(id) { return this.http.download(`/attachments/${encodeURIComponent(id)}/download`); }
  async listAttachmentAudit(params = {}) { return (await this.http.get('/attachments/audit', params)).data; }

  // --- Doc Drawer documentation plugin ------------------------------------
  async listDrawerTemplates() { return (await this.http.get('/drawer/templates')).data; }
  async listDrawerComments(nodeId) { return (await this.http.get(`/drawer/nodes/${encodeURIComponent(nodeId)}/comments`)).data; }
  async createDrawerComment(nodeId, payload) { return (await this.http.post(`/drawer/nodes/${encodeURIComponent(nodeId)}/comments`, payload)).data; }
  async resolveDrawerComment(commentId) { return (await this.http.post(`/drawer/comments/${encodeURIComponent(commentId)}/resolve`, {})).data; }
  async reopenDrawerComment(commentId) { return (await this.http.post(`/drawer/comments/${encodeURIComponent(commentId)}/reopen`, {})).data; }
  async deleteDrawerComment(commentId) { return (await this.http.delete(`/drawer/comments/${encodeURIComponent(commentId)}`)).data; }
  async createDrawerTemplate(payload) { return (await this.http.post('/drawer/templates', payload)).data; }
  async updateDrawerTemplate(id, payload) { return (await this.http.patch(`/drawer/templates/${encodeURIComponent(id)}`, payload)).data; }
  async deleteDrawerTemplate(id) { return (await this.http.delete(`/drawer/templates/${encodeURIComponent(id)}`)).data; }
  async listDrawers() { return (await this.http.get('/drawer/drawers')).data; }
  async getDrawer(id) { return (await this.http.get(`/drawer/drawers/${encodeURIComponent(id)}`)).data; }
  async createDrawer(payload) { return (await this.http.post('/drawer/drawers', payload)).data; }
  async updateDrawer(id, payload) { return (await this.http.patch(`/drawer/drawers/${encodeURIComponent(id)}`, payload)).data; }
  async updateDrawerAccess(id, payload) { return (await this.http.patch(`/drawer/drawers/${encodeURIComponent(id)}/access`, payload)).data; }
  async archiveDrawer(id) { return (await this.http.post(`/drawer/drawers/${encodeURIComponent(id)}/archive`, {})).data; }
  async restoreDrawer(id) { return (await this.http.post(`/drawer/drawers/${encodeURIComponent(id)}/restore`, {})).data; }
  async createDrawerNode(drawerId, payload) { return (await this.http.post(`/drawer/drawers/${encodeURIComponent(drawerId)}/nodes`, payload)).data; }
  async getDrawerNode(id) { return (await this.http.get(`/drawer/nodes/${encodeURIComponent(id)}`)).data; }
  async updateDrawerNode(id, payload) { return (await this.http.patch(`/drawer/nodes/${encodeURIComponent(id)}`, payload)).data; }
  async getDrawerNodeAccess(id) { return (await this.http.get(`/drawer/nodes/${encodeURIComponent(id)}/access`)).data; }
  async updateDrawerNodeAccess(id, payload) { return (await this.http.patch(`/drawer/nodes/${encodeURIComponent(id)}/access`, payload)).data; }
  async deleteDrawerNode(id) { return (await this.http.delete(`/drawer/nodes/${encodeURIComponent(id)}`)).data; }
  async archiveDrawerNode(id) { return (await this.http.post(`/drawer/nodes/${encodeURIComponent(id)}/archive`, {})).data; }
  async restoreDrawerNode(id) { return (await this.http.post(`/drawer/nodes/${encodeURIComponent(id)}/restore`, {})).data; }
  async saveDrawerPage(id, payload) { return (await this.http.post(`/drawer/nodes/${encodeURIComponent(id)}/revisions`, payload)).data; }
  async drawerWorkflow(id, payload) { return (await this.http.post(`/drawer/nodes/${encodeURIComponent(id)}/workflow`, payload)).data; }
  async listTasks(params = {}) { return (await this.http.get('/tasks', params)).data; }
  async createTask(payload) { return (await this.http.post('/tasks', payload)).data; }
  async updateTask(id, payload) { return (await this.http.patch(`/tasks/${encodeURIComponent(id)}`, payload)).data; }
  async completeTask(id) { return (await this.http.post(`/tasks/${encodeURIComponent(id)}/complete`, {})).data; }
  async deleteTask(id) { return (await this.http.delete(`/tasks/${encodeURIComponent(id)}`)).data; }
  async listApprovals(params = {}) { return (await this.http.get('/approvals', params)).data; }
  async createApproval(payload) { return (await this.http.post('/approvals', payload)).data; }
  async decideApproval(id, payload) { return (await this.http.post(`/approvals/${encodeURIComponent(id)}/decide`, payload)).data; }
  async cancelApproval(id, payload = {}) { return (await this.http.post(`/approvals/${encodeURIComponent(id)}/cancel`, payload)).data; }

  async listDrawerRevisions(id) { return (await this.http.get(`/drawer/nodes/${encodeURIComponent(id)}/revisions`)).data; }
  async getDrawerRevision(id, revisionId) { return (await this.http.get(`/drawer/nodes/${encodeURIComponent(id)}/revisions/${encodeURIComponent(revisionId)}`)).data; }
  async uploadDrawerImage(drawerId, file, nodeId = '') {
    const fd = new FormData();
    if (nodeId) fd.append('nodeId', nodeId);
    fd.append('file', file, file.name || 'image.png');
    return (await this.http.upload(`/drawer/drawers/${encodeURIComponent(drawerId)}/images`, fd)).data;
  }
  async uploadDrawerFile(drawerId, file, { parentId = '', title = '', restricted = false } = {}) {
    const fd = new FormData();
    if (parentId) fd.append('parentId', parentId);
    if (title) fd.append('title', title);
    if (restricted) fd.append('restricted', '1');
    fd.append('file', file, file.name || 'file');
    return (await this.http.upload(`/drawer/drawers/${encodeURIComponent(drawerId)}/files`, fd)).data;
  }
  async uploadDrawerFileVersion(nodeId, file) {
    const fd = new FormData();
    fd.append('file', file, file.name || 'file');
    return (await this.http.upload(`/drawer/nodes/${encodeURIComponent(nodeId)}/files`, fd)).data;
  }
  async downloadDrawerFile(id) { return this.http.download(`/drawer/files/${encodeURIComponent(id)}/content?download=1`); }
  async getDrawerDiagram(fileId) { return (await this.http.get(`/drawer/files/${encodeURIComponent(fileId)}/diagram`)).data; }
  async listDrawerDiagrams(drawerId) { return (await this.http.get(`/drawer/drawers/${encodeURIComponent(drawerId)}/diagrams`)).data; }
  async listDrawerConnectors(params = {}) { return (await this.http.get('/drawer/connectors', params)).data; }
  async listDrawerConnectorOptions() { return (await this.http.get('/drawer/connectors/options')).data; }
  async getDrawerConnector(id) { return (await this.http.get(`/drawer/connectors/${encodeURIComponent(id)}`)).data; }
  async createDrawerConnector(payload) { return (await this.http.post('/drawer/connectors', payload)).data; }
  async updateDrawerConnector(id, payload) { return (await this.http.patch(`/drawer/connectors/${encodeURIComponent(id)}`, payload)).data; }
  async deleteDrawerConnector(id) { return (await this.http.delete(`/drawer/connectors/${encodeURIComponent(id)}`)).data; }
  async testDrawerConnector(id, payload = {}) { return (await this.http.post(`/drawer/connectors/${encodeURIComponent(id)}/test`, payload)).data; }
  async listDrawerConnectorAudit(params = {}) { return (await this.http.get('/drawer/connectors/audit', params)).data; }
  async invokeDrawerConnector(nodeId, connectorId, payload = {}) { return (await this.http.post(`/drawer/nodes/${encodeURIComponent(nodeId)}/connectors/${encodeURIComponent(connectorId)}/invoke`, payload)).data; }
  async listDrawerManifests(nodeId) { return (await this.http.get(`/drawer/nodes/${encodeURIComponent(nodeId)}/manifests`)).data; }
  async createDrawerManifest(nodeId, payload) { return (await this.http.post(`/drawer/nodes/${encodeURIComponent(nodeId)}/manifests`, payload)).data; }
  async getDrawerManifest(id) { return (await this.http.get(`/drawer/manifests/${encodeURIComponent(id)}`)).data; }
  async attachDrawerManifestPdf(id, payload) { return (await this.http.post(`/drawer/manifests/${encodeURIComponent(id)}/pdf`, payload)).data; }
  async addDrawerManifestSignature(id, payload) { return (await this.http.post(`/drawer/manifests/${encodeURIComponent(id)}/signatures`, payload)).data; }
  async revokeDrawerManifestSignature(id, sigId, payload) { return (await this.http.post(`/drawer/manifests/${encodeURIComponent(id)}/signatures/${encodeURIComponent(sigId)}/revoke`, payload)).data; }
  async revokeDrawerManifest(id, payload) { return (await this.http.post(`/drawer/manifests/${encodeURIComponent(id)}/revoke`, payload)).data; }
  async verifyDrawerManifest(id) { return (await this.http.get(`/drawer/manifests/${encodeURIComponent(id)}/verify`)).data; }
  async downloadDrawerManifestPdf(id) { return this.http.download(`/drawer/manifests/${encodeURIComponent(id)}/pdf?download=1`); }
  async downloadDrawerManifestBundle(id) { return this.http.download(`/drawer/manifests/${encodeURIComponent(id)}/bundle`); }

  // --- Privacy (public and staff request centre) ---------------------------
  async unsubscribe(token) {
    return (await this.http.post('/privacy/unsubscribe', { token })).data;
  }
  async getPrivacyRequestOptions(params = {}) { return (await this.http.get('/privacy/request-options', params)).data; }
  async submitPrivacyRequest(payload) { return (await this.http.post('/privacy/requests', payload)).data; }
  async getPrivacyRequestStatus(token) { return (await this.http.get('/privacy/requests/status', { token })).data; }
  async verifyPrivacyRequest(token) { return (await this.http.post('/privacy/requests/verify', { token })).data; }
  async listPrivacyRequests(params = {}) { return (await this.http.get('/governance/privacy/requests', params)).data; }
  async getPrivacyRequest(id) { return (await this.http.get(`/governance/privacy/requests/${encodeURIComponent(id)}`)).data; }
  async updatePrivacyRequest(id, payload) { return (await this.http.patch(`/governance/privacy/requests/${encodeURIComponent(id)}`, payload)).data; }
  async verifyPrivacyRequestStaff(id, payload = {}) { return (await this.http.post(`/governance/privacy/requests/${encodeURIComponent(id)}/verify`, payload)).data; }
  async preparePrivacyExport(id, payload = {}) { return (await this.http.post(`/governance/privacy/requests/${encodeURIComponent(id)}/export`, payload)).data; }
  async downloadPrivacyExport(id) { return this.http.download(`/governance/privacy/requests/${encodeURIComponent(id)}/export`); }
  async previewPrivacyErasure(id) { return (await this.http.post(`/governance/privacy/requests/${encodeURIComponent(id)}/erasure/preview`, {})).data; }
  async executePrivacyErasure(id, payload) { return (await this.http.post(`/governance/privacy/requests/${encodeURIComponent(id)}/erasure/execute`, payload)).data; }
  async getPrivacyRequestLinks(id) { return (await this.http.get(`/governance/privacy/requests/${encodeURIComponent(id)}/links`)).data; }
  // --- Sale Sail CRM app ---------------------------------------------------
  async getSaleSailOverview() { return (await this.http.get('/sale-sail/overview')).data; }
  async listSaleSailChecklist() { return (await this.http.get('/sale-sail/checklist')).data; }
  async listSaleSailCampaigns(params = {}) { return (await this.http.get('/sale-sail/campaigns', params)).data; }
  async createSaleSailCampaign(payload) { return (await this.http.post('/sale-sail/campaigns', payload)).data; }
  async updateSaleSailCampaign(id, payload) { return (await this.http.patch(`/sale-sail/campaigns/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSaleSailCampaign(id) { return (await this.http.delete(`/sale-sail/campaigns/${encodeURIComponent(id)}`)).data; }
  async listSaleSailLeads(params = {}) { return (await this.http.get('/sale-sail/leads', params)).data; }
  async getSaleSailLead(id) { return (await this.http.get(`/sale-sail/leads/${encodeURIComponent(id)}`)).data; }
  async createSaleSailLead(payload) { return (await this.http.post('/sale-sail/leads', payload)).data; }
  async updateSaleSailLead(id, payload) { return (await this.http.patch(`/sale-sail/leads/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSaleSailLead(id) { return (await this.http.delete(`/sale-sail/leads/${encodeURIComponent(id)}`)).data; }
  async updateSaleSailLeadChecklist(id, itemId, done, fields) {
    const payload = {};
    if (done !== undefined && done !== null) payload.done = done;
    if (fields !== undefined && fields !== null) payload.fields = fields;
    return (await this.http.post(`/sale-sail/leads/${encodeURIComponent(id)}/checklist/${encodeURIComponent(itemId)}`, payload)).data;
  }
  async transferSaleSailLead(id, payload = {}) { return (await this.http.post(`/sale-sail/leads/${encodeURIComponent(id)}/transfer`, payload)).data; }
  async claimSaleSailLead(id) { return (await this.http.post(`/sale-sail/leads/${encodeURIComponent(id)}/claim`, {})).data; }
  async assignSaleSailLead(id, payload) { return (await this.http.post(`/sale-sail/leads/${encodeURIComponent(id)}/assign`, payload)).data; }
  async listSaleSailOpportunities(params = {}) { return (await this.http.get('/sale-sail/opportunities', params)).data; }
  async getSaleSailOpportunity(id) { return (await this.http.get(`/sale-sail/opportunities/${encodeURIComponent(id)}`)).data; }
  async createSaleSailOpportunity(payload) { return (await this.http.post('/sale-sail/opportunities', payload)).data; }
  async updateSaleSailOpportunity(id, payload) { return (await this.http.patch(`/sale-sail/opportunities/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSaleSailOpportunity(id) { return (await this.http.delete(`/sale-sail/opportunities/${encodeURIComponent(id)}`)).data; }
  async updateSaleSailOpportunityChecklist(id, itemId, done, fields) {
    const payload = {};
    if (done !== undefined && done !== null) payload.done = done;
    if (fields !== undefined && fields !== null) payload.fields = fields;
    return (await this.http.post(`/sale-sail/opportunities/${encodeURIComponent(id)}/checklist/${encodeURIComponent(itemId)}`, payload)).data;
  }
  async transferSaleSailOpportunity(id, payload = {}) { return (await this.http.post(`/sale-sail/opportunities/${encodeURIComponent(id)}/transfer`, payload)).data; }
  async claimSaleSailOpportunity(id) { return (await this.http.post(`/sale-sail/opportunities/${encodeURIComponent(id)}/claim`, {})).data; }
  async assignSaleSailOpportunity(id, payload) { return (await this.http.post(`/sale-sail/opportunities/${encodeURIComponent(id)}/assign`, payload)).data; }
  async listSaleSailOffers(params = {}) { return (await this.http.get('/sale-sail/offers', params)).data; }
  async createSaleSailOffer(payload) { return (await this.http.post('/sale-sail/offers', payload)).data; }
  async updateSaleSailOffer(id, payload) { return (await this.http.patch(`/sale-sail/offers/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSaleSailOffer(id) { return (await this.http.delete(`/sale-sail/offers/${encodeURIComponent(id)}`)).data; }
  async submitSaleSailOffer(id) { return (await this.http.post(`/sale-sail/offers/${encodeURIComponent(id)}/submit`, {})).data; }
  async approveSaleSailOffer(id, payload = {}) { return (await this.http.post(`/sale-sail/offers/${encodeURIComponent(id)}/approve`, payload)).data; }
  async sendSaleSailOffer(id) { return (await this.http.post(`/sale-sail/offers/${encodeURIComponent(id)}/send`, {})).data; }
  async requestChangesSaleSailOffer(id, payload = {}) { return (await this.http.post(`/sale-sail/offers/${encodeURIComponent(id)}/request-changes`, payload)).data; }
  async listSaleSailCompanies(params = {}) { return (await this.http.get('/sale-sail/companies', params)).data; }
  async createSaleSailCompany(payload) { return (await this.http.post('/sale-sail/companies', payload)).data; }
  async updateSaleSailCompany(id, payload) { return (await this.http.patch(`/sale-sail/companies/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSaleSailCompany(id) { return (await this.http.delete(`/sale-sail/companies/${encodeURIComponent(id)}`)).data; }
  async listSaleSailContacts(params = {}) { return (await this.http.get('/sale-sail/contacts', params)).data; }
  async createSaleSailContact(payload) { return (await this.http.post('/sale-sail/contacts', payload)).data; }
  async updateSaleSailContact(id, payload) { return (await this.http.patch(`/sale-sail/contacts/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSaleSailContact(id) { return (await this.http.delete(`/sale-sail/contacts/${encodeURIComponent(id)}`)).data; }
  async listSaleSailActivities(params = {}) { return (await this.http.get('/sale-sail/activities', params)).data; }
  async createSaleSailActivity(payload) { return (await this.http.post('/sale-sail/activities', payload)).data; }
  async completeSaleSailActivity(id) { return (await this.http.post(`/sale-sail/activities/${encodeURIComponent(id)}/complete`, {})).data; }
  async deleteSaleSailActivity(id) { return (await this.http.delete(`/sale-sail/activities/${encodeURIComponent(id)}`)).data; }
  async getSaleSailFollowUps(params = {}) { return (await this.http.get('/sale-sail/follow-ups', params)).data; }
  async getSaleSailCustomers() { return (await this.http.get('/sale-sail/customers')).data; }
  async getSaleSailReports(params = {}) { return (await this.http.get('/sale-sail/reports', params)).data; }
  async postSaleSailInbound(payload) { return (await this.http.post('/sale-sail/inbound', payload)).data; }
  async getSaleSailMailSettings() { return (await this.http.get('/sale-sail/mail/settings')).data; }
  async saveSaleSailMailSettings(payload) { return (await this.http.patch('/sale-sail/mail/settings', payload)).data; }
  async getSaleSailInboundPolicy() { return (await this.http.get('/sale-sail/inbound-policy')).data; }
  async getSkywriterOverview() { return (await this.http.get('/skywriter/overview')).data; }
  async getSkywriterControlPlane(params = {}) { return (await this.http.get('/skywriter/control-plane', params)).data; }
  async refreshSkywriterControlPlane(payload = {}) { return (await this.http.post('/skywriter/control-plane/refresh', payload)).data; }
  async failoverSkywriterControlPlane(payload = {}) { return (await this.http.post('/skywriter/control-plane/failover', payload)).data; }
  async fenceSkywriterControlPlane(payload = {}) { return (await this.http.post('/skywriter/control-plane/fence', payload)).data; }
  async unfenceSkywriterControlPlane(payload = {}) { return (await this.http.post('/skywriter/control-plane/unfence', payload)).data; }
  async listSkywriterSites(params = {}) { return (await this.http.get('/skywriter/sites', params)).data; }
  async getSkywriterSite(id) { return (await this.http.get(`/skywriter/sites/${encodeURIComponent(id)}`)).data; }
  async createSkywriterSite(payload) { return (await this.http.post('/skywriter/sites', payload)).data; }
  async updateSkywriterSite(id, payload) { return (await this.http.patch(`/skywriter/sites/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterSite(id) { return (await this.http.delete(`/skywriter/sites/${encodeURIComponent(id)}`)).data; }
  async fenceSkywriterSite(id, payload = {}) { return (await this.http.post(`/skywriter/sites/${encodeURIComponent(id)}/fence`, payload)).data; }
  async unfenceSkywriterSite(id, payload = {}) { return (await this.http.post(`/skywriter/sites/${encodeURIComponent(id)}/unfence`, payload)).data; }
  async listSkywriterClusters(params = {}) { return (await this.http.get('/skywriter/clusters', params)).data; }
  async getSkywriterCluster(id) { return (await this.http.get(`/skywriter/clusters/${encodeURIComponent(id)}`)).data; }
  async createSkywriterCluster(payload) { return (await this.http.post('/skywriter/clusters', payload)).data; }
  async updateSkywriterCluster(id, payload) { return (await this.http.patch(`/skywriter/clusters/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterCluster(id) { return (await this.http.delete(`/skywriter/clusters/${encodeURIComponent(id)}`)).data; }
  async listSkywriterHosts(params = {}) { return (await this.http.get('/skywriter/hosts', params)).data; }
  async getSkywriterHost(id) { return (await this.http.get(`/skywriter/hosts/${encodeURIComponent(id)}`)).data; }
  async createSkywriterHost(payload) { return (await this.http.post('/skywriter/hosts', payload)).data; }
  async updateSkywriterHost(id, payload) { return (await this.http.patch(`/skywriter/hosts/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterHost(id) { return (await this.http.delete(`/skywriter/hosts/${encodeURIComponent(id)}`)).data; }
  async transitionSkywriterHost(id, payload) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/transition`, payload)).data; }
  async enrollSkywriterHost(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/enroll`, payload)).data; }
  async reimageSkywriterHost(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/reimage`, payload)).data; }
  async retireSkywriterHost(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/retire`, payload)).data; }
  async listSkywriterCmdbLinks(params = {}) { return (await this.http.get('/skywriter/cmdb-links', params)).data; }
  async linkSkywriterHostCmdb(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/cmdb-link`, payload)).data; }
  async unlinkSkywriterHostCmdb(id) { return (await this.http.delete(`/skywriter/hosts/${encodeURIComponent(id)}/cmdb-link`)).data; }
  async reconcileSkywriterHostCmdb(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/cmdb-reconcile`, payload)).data; }
  async fenceSkywriterHost(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/fence`, payload)).data; }
  async unfenceSkywriterHost(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/unfence`, payload)).data; }
  async drainSkywriterHost(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/drain`, payload)).data; }
  async evacuateSkywriterHost(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/evacuate`, payload)).data; }
  async resumeSkywriterHost(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/resume`, payload)).data; }
  async replaceSkywriterHost(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/replace`, payload)).data; }
  async rebalanceSkywriterCluster(id, payload = {}) { return (await this.http.post(`/skywriter/clusters/${encodeURIComponent(id)}/rebalance`, payload)).data; }
  async listSkywriterHealingPolicies(params = {}) { return (await this.http.get('/skywriter/healing-policies', params)).data; }
  async getSkywriterHealingPolicy(id) { return (await this.http.get(`/skywriter/healing-policies/${encodeURIComponent(id)}`)).data; }
  async createSkywriterHealingPolicy(payload) { return (await this.http.post('/skywriter/healing-policies', payload)).data; }
  async updateSkywriterHealingPolicy(id, payload) { return (await this.http.patch(`/skywriter/healing-policies/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterHealingPolicy(id) { return (await this.http.delete(`/skywriter/healing-policies/${encodeURIComponent(id)}`)).data; }
  async pauseSkywriterHealingPolicy(id, payload = {}) { return (await this.http.post(`/skywriter/healing-policies/${encodeURIComponent(id)}/pause`, payload)).data; }
  async resumeSkywriterHealingPolicy(id, payload = {}) { return (await this.http.post(`/skywriter/healing-policies/${encodeURIComponent(id)}/resume`, payload)).data; }
  async evaluateSkywriterHealing(payload = {}) { return (await this.http.post('/skywriter/healing/evaluate', payload)).data; }
  async getSkywriterHealingStatus() { return (await this.http.get('/skywriter/healing/status')).data; }
  async setSkywriterHealingKillSwitch(payload = {}) { return (await this.http.post('/skywriter/healing/kill-switch', payload)).data; }
  async listSkywriterHealingActions(params = {}) { return (await this.http.get('/skywriter/healing-actions', params)).data; }
  async getSkywriterHealingAction(id) { return (await this.http.get(`/skywriter/healing-actions/${encodeURIComponent(id)}`)).data; }
  async listSkywriterAlertRules(params = {}) { return (await this.http.get('/skywriter/alert-rules', params)).data; }
  async getSkywriterAlertRule(id) { return (await this.http.get(`/skywriter/alert-rules/${encodeURIComponent(id)}`)).data; }
  async createSkywriterAlertRule(payload) { return (await this.http.post('/skywriter/alert-rules', payload)).data; }
  async updateSkywriterAlertRule(id, payload) { return (await this.http.patch(`/skywriter/alert-rules/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterAlertRule(id) { return (await this.http.delete(`/skywriter/alert-rules/${encodeURIComponent(id)}`)).data; }
  async listSkywriterAlerts(params = {}) { return (await this.http.get('/skywriter/alerts', params)).data; }
  async getSkywriterAlert(id) { return (await this.http.get(`/skywriter/alerts/${encodeURIComponent(id)}`)).data; }
  async acknowledgeSkywriterAlert(id, payload = {}) { return (await this.http.post(`/skywriter/alerts/${encodeURIComponent(id)}/acknowledge`, payload)).data; }
  async resolveSkywriterAlert(id, payload = {}) { return (await this.http.post(`/skywriter/alerts/${encodeURIComponent(id)}/resolve`, payload)).data; }
  async suppressSkywriterAlert(id, payload = {}) { return (await this.http.post(`/skywriter/alerts/${encodeURIComponent(id)}/suppress`, payload)).data; }
  async getSkywriterHealth() { return (await this.http.get('/skywriter/health')).data; }
  async evaluateSkywriterHealth(payload = {}) { return (await this.http.post('/skywriter/health/evaluate', payload)).data; }
  async scanSkywriterHealth(payload = {}) { return (await this.http.post('/skywriter/health/scan', payload)).data; }
  async listSkywriterBackupPolicies(params = {}) { return (await this.http.get('/skywriter/backup-policies', params)).data; }
  async getSkywriterBackupPolicy(id) { return (await this.http.get(`/skywriter/backup-policies/${encodeURIComponent(id)}`)).data; }
  async createSkywriterBackupPolicy(payload) { return (await this.http.post('/skywriter/backup-policies', payload)).data; }
  async updateSkywriterBackupPolicy(id, payload) { return (await this.http.patch(`/skywriter/backup-policies/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterBackupPolicy(id) { return (await this.http.delete(`/skywriter/backup-policies/${encodeURIComponent(id)}`)).data; }
  async runSkywriterBackupPolicy(id, payload = {}) { return (await this.http.post(`/skywriter/backup-policies/${encodeURIComponent(id)}/backup`, payload)).data; }
  async listSkywriterReplicationPolicies(params = {}) { return (await this.http.get('/skywriter/replication-policies', params)).data; }
  async getSkywriterReplicationPolicy(id) { return (await this.http.get(`/skywriter/replication-policies/${encodeURIComponent(id)}`)).data; }
  async createSkywriterReplicationPolicy(payload) { return (await this.http.post('/skywriter/replication-policies', payload)).data; }
  async updateSkywriterReplicationPolicy(id, payload) { return (await this.http.patch(`/skywriter/replication-policies/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterReplicationPolicy(id) { return (await this.http.delete(`/skywriter/replication-policies/${encodeURIComponent(id)}`)).data; }
  async syncSkywriterReplicationPolicy(id, payload = {}) { return (await this.http.post(`/skywriter/replication-policies/${encodeURIComponent(id)}/sync`, payload)).data; }
  async listSkywriterRestorePoints(params = {}) { return (await this.http.get('/skywriter/restore-points', params)).data; }
  async getSkywriterRestorePoint(id) { return (await this.http.get(`/skywriter/restore-points/${encodeURIComponent(id)}`)).data; }
  async deleteSkywriterRestorePoint(id) { return (await this.http.delete(`/skywriter/restore-points/${encodeURIComponent(id)}`)).data; }
  async verifySkywriterRestorePoint(id, payload = {}) { return (await this.http.post(`/skywriter/restore-points/${encodeURIComponent(id)}/verify`, payload)).data; }
  async listSkywriterRecoveryPlans(params = {}) { return (await this.http.get('/skywriter/recovery-plans', params)).data; }
  async getSkywriterRecoveryPlan(id) { return (await this.http.get(`/skywriter/recovery-plans/${encodeURIComponent(id)}`)).data; }
  async createSkywriterRecoveryPlan(payload) { return (await this.http.post('/skywriter/recovery-plans', payload)).data; }
  async updateSkywriterRecoveryPlan(id, payload) { return (await this.http.patch(`/skywriter/recovery-plans/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterRecoveryPlan(id) { return (await this.http.delete(`/skywriter/recovery-plans/${encodeURIComponent(id)}`)).data; }
  async drillSkywriterRecoveryPlan(id, payload = {}) { return (await this.http.post(`/skywriter/recovery-plans/${encodeURIComponent(id)}/drill`, payload)).data; }
  async failoverSkywriterRecoveryPlan(id, payload = {}) { return (await this.http.post(`/skywriter/recovery-plans/${encodeURIComponent(id)}/failover`, payload)).data; }
  async failbackSkywriterRecoveryPlan(id, payload = {}) { return (await this.http.post(`/skywriter/recovery-plans/${encodeURIComponent(id)}/failback`, payload)).data; }
  async executeSkywriterRecoveryPlan(id, payload = {}) { return (await this.http.post(`/skywriter/recovery-plans/${encodeURIComponent(id)}/execute`, payload)).data; }
  async approveSkywriterRecoveryPlan(id, payload = {}) { return (await this.http.post(`/skywriter/recovery-plans/${encodeURIComponent(id)}/approve`, payload)).data; }
  async listSkywriterRecoveryRuns(params = {}) { return (await this.http.get('/skywriter/recovery-runs', params)).data; }
  async getSkywriterRecoveryRun(id) { return (await this.http.get(`/skywriter/recovery-runs/${encodeURIComponent(id)}`)).data; }
  async listSkywriterRollouts(params = {}) { return (await this.http.get('/skywriter/rollouts', params)).data; }
  async getSkywriterRollout(id) { return (await this.http.get(`/skywriter/rollouts/${encodeURIComponent(id)}`)).data; }
  async createSkywriterImageRollout(imageId, payload) { return (await this.http.post(`/skywriter/host-images/${encodeURIComponent(imageId)}/rollouts`, payload)).data; }
  async previewSkywriterImageRollout(imageId, payload) { return (await this.http.post(`/skywriter/host-images/${encodeURIComponent(imageId)}/rollouts/preview`, payload)).data; }
  async createSkywriterConfigRollout(configId, payload) { return (await this.http.post(`/skywriter/host-configs/${encodeURIComponent(configId)}/rollouts`, payload)).data; }
  async previewSkywriterConfigRollout(configId, payload) { return (await this.http.post(`/skywriter/host-configs/${encodeURIComponent(configId)}/rollouts/preview`, payload)).data; }
  async pauseSkywriterRollout(id, payload = {}) { return (await this.http.post(`/skywriter/rollouts/${encodeURIComponent(id)}/pause`, payload)).data; }
  async resumeSkywriterRollout(id, payload = {}) { return (await this.http.post(`/skywriter/rollouts/${encodeURIComponent(id)}/resume`, payload)).data; }
  async approveSkywriterRollout(id, payload = {}) { return (await this.http.post(`/skywriter/rollouts/${encodeURIComponent(id)}/approve`, payload)).data; }
  async abortSkywriterRollout(id, payload = {}) { return (await this.http.post(`/skywriter/rollouts/${encodeURIComponent(id)}/abort`, payload)).data; }
  async rollbackSkywriterRollout(id, payload = {}) { return (await this.http.post(`/skywriter/rollouts/${encodeURIComponent(id)}/rollback`, payload)).data; }
  async deleteSkywriterRollout(id) { return (await this.http.delete(`/skywriter/rollouts/${encodeURIComponent(id)}`)).data; }
  async listSkywriterHostImages(params = {}) { return (await this.http.get('/skywriter/host-images', params)).data; }
  async getSkywriterHostImage(id) { return (await this.http.get(`/skywriter/host-images/${encodeURIComponent(id)}`)).data; }
  async createSkywriterHostImage(payload) { return (await this.http.post('/skywriter/host-images', payload)).data; }
  async updateSkywriterHostImage(id, payload) { return (await this.http.patch(`/skywriter/host-images/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterHostImage(id) { return (await this.http.delete(`/skywriter/host-images/${encodeURIComponent(id)}`)).data; }
  async listSkywriterHostConfigs(params = {}) { return (await this.http.get('/skywriter/host-configs', params)).data; }
  async getSkywriterHostConfig(id) { return (await this.http.get(`/skywriter/host-configs/${encodeURIComponent(id)}`)).data; }
  async createSkywriterHostConfig(payload) { return (await this.http.post('/skywriter/host-configs', payload)).data; }
  async updateSkywriterHostConfig(id, payload) { return (await this.http.patch(`/skywriter/host-configs/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterHostConfig(id) { return (await this.http.delete(`/skywriter/host-configs/${encodeURIComponent(id)}`)).data; }
  async listSkywriterStorageClusters(params = {}) { return (await this.http.get('/skywriter/storage-clusters', params)).data; }
  async getSkywriterStorageCluster(id) { return (await this.http.get(`/skywriter/storage-clusters/${encodeURIComponent(id)}`)).data; }
  async createSkywriterStorageCluster(payload) { return (await this.http.post('/skywriter/storage-clusters', payload)).data; }
  async updateSkywriterStorageCluster(id, payload) { return (await this.http.patch(`/skywriter/storage-clusters/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterStorageCluster(id) { return (await this.http.delete(`/skywriter/storage-clusters/${encodeURIComponent(id)}`)).data; }
  async listSkywriterStoragePools(params = {}) { return (await this.http.get('/skywriter/storage-pools', params)).data; }
  async getSkywriterStoragePool(id) { return (await this.http.get(`/skywriter/storage-pools/${encodeURIComponent(id)}`)).data; }
  async createSkywriterStoragePool(payload) { return (await this.http.post('/skywriter/storage-pools', payload)).data; }
  async updateSkywriterStoragePool(id, payload) { return (await this.http.patch(`/skywriter/storage-pools/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterStoragePool(id, payload = {}) { return (await this.http.delete(`/skywriter/storage-pools/${encodeURIComponent(id)}`, payload)).data; }
  async listSkywriterFabricProfiles(params = {}) { return (await this.http.get('/skywriter/fabric-profiles', params)).data; }
  async getSkywriterFabricProfile(id) { return (await this.http.get(`/skywriter/fabric-profiles/${encodeURIComponent(id)}`)).data; }
  async createSkywriterFabricProfile(payload) { return (await this.http.post('/skywriter/fabric-profiles', payload)).data; }
  async updateSkywriterFabricProfile(id, payload) { return (await this.http.patch(`/skywriter/fabric-profiles/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterFabricProfile(id) { return (await this.http.delete(`/skywriter/fabric-profiles/${encodeURIComponent(id)}`)).data; }
  async listSkywriterNetworks(params = {}) { return (await this.http.get('/skywriter/networks', params)).data; }
  async getSkywriterNetwork(id) { return (await this.http.get(`/skywriter/networks/${encodeURIComponent(id)}`)).data; }
  async createSkywriterNetwork(payload) { return (await this.http.post('/skywriter/networks', payload)).data; }
  async updateSkywriterNetwork(id, payload) { return (await this.http.patch(`/skywriter/networks/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterNetwork(id, payload = {}) { return (await this.http.delete(`/skywriter/networks/${encodeURIComponent(id)}`, payload)).data; }
  async listSkywriterSubnets(params = {}) { return (await this.http.get('/skywriter/subnets', params)).data; }
  async getSkywriterSubnet(id) { return (await this.http.get(`/skywriter/subnets/${encodeURIComponent(id)}`)).data; }
  async createSkywriterSubnet(payload) { return (await this.http.post('/skywriter/subnets', payload)).data; }
  async updateSkywriterSubnet(id, payload) { return (await this.http.patch(`/skywriter/subnets/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterSubnet(id, payload = {}) { return (await this.http.delete(`/skywriter/subnets/${encodeURIComponent(id)}`, payload)).data; }
  async listSkywriterVolumes(params = {}) { return (await this.http.get('/skywriter/volumes', params)).data; }
  async getSkywriterVolume(id) { return (await this.http.get(`/skywriter/volumes/${encodeURIComponent(id)}`)).data; }
  async createSkywriterVolume(payload) { return (await this.http.post('/skywriter/volumes', payload)).data; }
  async updateSkywriterVolume(id, payload) { return (await this.http.patch(`/skywriter/volumes/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterVolume(id, payload = {}) { return (await this.http.delete(`/skywriter/volumes/${encodeURIComponent(id)}`, payload)).data; }
  async cloneSkywriterVolume(id, payload = {}) { return (await this.http.post(`/skywriter/volumes/${encodeURIComponent(id)}/clone`, payload)).data; }
  async listSkywriterSnapshots(params = {}) { return (await this.http.get('/skywriter/snapshots', params)).data; }
  async getSkywriterSnapshot(id) { return (await this.http.get(`/skywriter/snapshots/${encodeURIComponent(id)}`)).data; }
  async createSkywriterSnapshot(payload) { return (await this.http.post('/skywriter/snapshots', payload)).data; }
  async deleteSkywriterSnapshot(id, payload = {}) { return (await this.http.delete(`/skywriter/snapshots/${encodeURIComponent(id)}`, payload)).data; }
  async listSkywriterQuotas(params = {}) { return (await this.http.get('/skywriter/quotas', params)).data; }
  async listSkywriterUsage(params = {}) { return (await this.http.get('/skywriter/usage', params)).data; }
  async getSkywriterUsageRollup(id) { return (await this.http.get(`/skywriter/usage/${encodeURIComponent(id)}`)).data; }
  async getSkywriterQuota(id) { return (await this.http.get(`/skywriter/quotas/${encodeURIComponent(id)}`)).data; }
  async createSkywriterQuota(payload) { return (await this.http.post('/skywriter/quotas', payload)).data; }
  async updateSkywriterQuota(id, payload) { return (await this.http.patch(`/skywriter/quotas/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterQuota(id) { return (await this.http.delete(`/skywriter/quotas/${encodeURIComponent(id)}`)).data; }
  async evaluateSkywriterQuota(id, payload = {}) { return (await this.http.post(`/skywriter/quotas/${encodeURIComponent(id)}/evaluate`, payload)).data; }
  async listSkywriterIpAllocations(params = {}) { return (await this.http.get('/skywriter/ip-allocations', params)).data; }
  async getSkywriterIpAllocation(id) { return (await this.http.get(`/skywriter/ip-allocations/${encodeURIComponent(id)}`)).data; }
  async allocateSkywriterIp(payload) { return (await this.http.post('/skywriter/ip-allocations', payload)).data; }
  async releaseSkywriterIp(id, payload = {}) { return (await this.http.post(`/skywriter/ip-allocations/${encodeURIComponent(id)}/release`, payload)).data; }
  async deleteSkywriterIpAllocation(id, payload = {}) { return (await this.http.delete(`/skywriter/ip-allocations/${encodeURIComponent(id)}`, payload)).data; }
  async listSkywriterNetworkAcls(params = {}) { return (await this.http.get('/skywriter/network-acls', params)).data; }
  async getSkywriterNetworkAcl(id) { return (await this.http.get(`/skywriter/network-acls/${encodeURIComponent(id)}`)).data; }
  async createSkywriterNetworkAcl(payload) { return (await this.http.post('/skywriter/network-acls', payload)).data; }
  async updateSkywriterNetworkAcl(id, payload) { return (await this.http.patch(`/skywriter/network-acls/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterNetworkAcl(id) { return (await this.http.delete(`/skywriter/network-acls/${encodeURIComponent(id)}`)).data; }
  async listSkywriterVmSpecs(params = {}) { return (await this.http.get('/skywriter/vm-specs', params)).data; }
  async getSkywriterVmSpec(id) { return (await this.http.get(`/skywriter/vm-specs/${encodeURIComponent(id)}`)).data; }
  async createSkywriterVmSpec(payload) { return (await this.http.post('/skywriter/vm-specs', payload)).data; }
  async updateSkywriterVmSpec(id, payload) { return (await this.http.patch(`/skywriter/vm-specs/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterVmSpec(id) { return (await this.http.delete(`/skywriter/vm-specs/${encodeURIComponent(id)}`)).data; }
  async listSkywriterVmPools(params = {}) { return (await this.http.get('/skywriter/vm-pools', params)).data; }
  async getSkywriterVmPool(id) { return (await this.http.get(`/skywriter/vm-pools/${encodeURIComponent(id)}`)).data; }
  async createSkywriterVmPool(payload) { return (await this.http.post('/skywriter/vm-pools', payload)).data; }
  async updateSkywriterVmPool(id, payload) { return (await this.http.patch(`/skywriter/vm-pools/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterVmPool(id) { return (await this.http.delete(`/skywriter/vm-pools/${encodeURIComponent(id)}`)).data; }
  async listSkywriterIsos(params = {}) { return (await this.http.get('/skywriter/isos', params)).data; }
  async getSkywriterIso(id) { return (await this.http.get(`/skywriter/isos/${encodeURIComponent(id)}`)).data; }
  async createSkywriterIso(payload) { return (await this.http.post('/skywriter/isos', payload)).data; }
  async updateSkywriterIso(id, payload) { return (await this.http.patch(`/skywriter/isos/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterIso(id) { return (await this.http.delete(`/skywriter/isos/${encodeURIComponent(id)}`)).data; }
  async listSkywriterTemplates(params = {}) { return (await this.http.get('/skywriter/templates', params)).data; }
  async listSkywriterGuestImages(params = {}) { return (await this.http.get('/skywriter/guest-images', params)).data; }
  async getSkywriterGuestImage(id) { return (await this.http.get(`/skywriter/guest-images/${encodeURIComponent(id)}`)).data; }
  async createSkywriterGuestImage(payload) { return (await this.http.post('/skywriter/guest-images', payload)).data; }
  async updateSkywriterGuestImage(id, payload) { return (await this.http.patch(`/skywriter/guest-images/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterGuestImage(id) { return (await this.http.delete(`/skywriter/guest-images/${encodeURIComponent(id)}`)).data; }
  async previewSkywriterCloudInit(payload) { return (await this.http.post('/skywriter/cloud-init/preview', payload)).data; }
  async getSkywriterTemplate(id) { return (await this.http.get(`/skywriter/templates/${encodeURIComponent(id)}`)).data; }
  async createSkywriterTemplate(payload) { return (await this.http.post('/skywriter/templates', payload)).data; }
  async updateSkywriterTemplate(id, payload) { return (await this.http.patch(`/skywriter/templates/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterTemplate(id, payload = {}) { return (await this.http.delete(`/skywriter/templates/${encodeURIComponent(id)}`, payload)).data; }
  async cloneSkywriterVmFromTemplate(id, payload = {}) { return (await this.http.post(`/skywriter/templates/${encodeURIComponent(id)}/clone`, payload)).data; }
  async listSkywriterVms(params = {}) { return (await this.http.get('/skywriter/virtual-machines', params)).data; }
  async getSkywriterVm(id) { return (await this.http.get(`/skywriter/virtual-machines/${encodeURIComponent(id)}`)).data; }
  async createSkywriterVm(payload) { return (await this.http.post('/skywriter/virtual-machines', payload)).data; }
  async updateSkywriterVm(id, payload) { return (await this.http.patch(`/skywriter/virtual-machines/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterVm(id, payload = {}) { return (await this.http.delete(`/skywriter/virtual-machines/${encodeURIComponent(id)}`, payload)).data; }
  async startSkywriterVm(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/start`, payload)).data; }
  async stopSkywriterVm(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/stop`, payload)).data; }
  async restartSkywriterVm(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/restart`, payload)).data; }
  async cloneSkywriterVm(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/clone`, payload)).data; }
  async snapshotSkywriterVm(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/snapshot`, payload)).data; }
  async convertSkywriterVmToTemplate(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/template`, payload)).data; }
  async requestSkywriterConsole(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/console`, payload)).data; }
  async migrateSkywriterVm(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/migrate`, payload)).data; }
  async evacuateSkywriterVm(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/evacuate`, payload)).data; }
  async linkSkywriterVmCmdb(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/cmdb-link`, payload)).data; }
  async unlinkSkywriterVmCmdb(id) { return (await this.http.delete(`/skywriter/virtual-machines/${encodeURIComponent(id)}/cmdb-link`)).data; }
  async reconcileSkywriterVmCmdb(id, payload = {}) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/cmdb-reconcile`, payload)).data; }
  async attachSkywriterVmVolume(id, payload) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/volumes`, payload)).data; }
  async detachSkywriterVmVolume(id, volumeId) { return (await this.http.delete(`/skywriter/virtual-machines/${encodeURIComponent(id)}/volumes/${encodeURIComponent(volumeId)}`)).data; }
  async attachSkywriterVmNetwork(id, payload) { return (await this.http.post(`/skywriter/virtual-machines/${encodeURIComponent(id)}/networks`, payload)).data; }
  async detachSkywriterVmNetwork(id, networkId) { return (await this.http.delete(`/skywriter/virtual-machines/${encodeURIComponent(id)}/networks/${encodeURIComponent(networkId)}`)).data; }
  async listSkywriterConsoleSessions(params = {}) { return (await this.http.get('/skywriter/console-sessions', params)).data; }
  async getSkywriterConsoleSession(id) { return (await this.http.get(`/skywriter/console-sessions/${encodeURIComponent(id)}`)).data; }
  async startSkywriterConsoleSession(id, payload) { return (await this.http.post(`/skywriter/console-sessions/${encodeURIComponent(id)}/start`, payload)).data; }
  async endSkywriterConsoleSession(id) { return (await this.http.post(`/skywriter/console-sessions/${encodeURIComponent(id)}/end`, {})).data; }
  async decideSkywriterOperationApproval(id, payload) { return (await this.http.post(`/skywriter/operations/${encodeURIComponent(id)}/approval`, payload)).data; }
  async listSkywriterLeases(params = {}) { return (await this.http.get('/skywriter/leases', params)).data; }
  async releaseSkywriterLease(id, payload = {}) { return (await this.http.post(`/skywriter/leases/${encodeURIComponent(id)}/release`, payload)).data; }
  async listSkywriterSecretRefs(params = {}) { return (await this.http.get('/skywriter/secret-refs', params)).data; }
  async getSkywriterSecretRef(id) { return (await this.http.get(`/skywriter/secret-refs/${encodeURIComponent(id)}`)).data; }
  async createSkywriterSecretRef(payload) { return (await this.http.post('/skywriter/secret-refs', payload)).data; }
  async updateSkywriterSecretRef(id, payload) { return (await this.http.patch(`/skywriter/secret-refs/${encodeURIComponent(id)}`, payload)).data; }
  async deactivateSkywriterSecretRef(id) { return (await this.http.delete(`/skywriter/secret-refs/${encodeURIComponent(id)}`)).data; }
  async listSkywriterOperations(params = {}) { return (await this.http.get('/skywriter/operations', params)).data; }
  async getSkywriterOperation(id) { return (await this.http.get(`/skywriter/operations/${encodeURIComponent(id)}`)).data; }
  async createSkywriterOperation(payload) { return (await this.http.post('/skywriter/operations', payload)).data; }
  async cancelSkywriterOperation(id) { return (await this.http.post(`/skywriter/operations/${encodeURIComponent(id)}/cancel`, {})).data; }
  async retrySkywriterOperation(id, payload = {}) { return (await this.http.post(`/skywriter/operations/${encodeURIComponent(id)}/retry`, payload)).data; }
  async listSkywriterPlans(params = {}) { return (await this.http.get('/skywriter/plans', params)).data; }
  async getSkywriterPlan(id) { return (await this.http.get(`/skywriter/plans/${encodeURIComponent(id)}`)).data; }
  async createSkywriterPlan(payload) { return (await this.http.post('/skywriter/plans', payload)).data; }
  async previewSkywriterPlan(payload) { return (await this.http.post('/skywriter/plans/preview', payload)).data; }
  async decideSkywriterPlanApproval(id, payload) { return (await this.http.post(`/skywriter/plans/${encodeURIComponent(id)}/approval`, payload)).data; }
  async pauseSkywriterPlan(id) { return (await this.http.post(`/skywriter/plans/${encodeURIComponent(id)}/pause`, {})).data; }
  async resumeSkywriterPlan(id) { return (await this.http.post(`/skywriter/plans/${encodeURIComponent(id)}/resume`, {})).data; }
  async cancelSkywriterPlan(id) { return (await this.http.post(`/skywriter/plans/${encodeURIComponent(id)}/cancel`, {})).data; }
  async retrySkywriterPlan(id, payload = {}) { return (await this.http.post(`/skywriter/plans/${encodeURIComponent(id)}/retry`, payload)).data; }
  async rollbackSkywriterPlan(id, payload = {}) { return (await this.http.post(`/skywriter/plans/${encodeURIComponent(id)}/rollback`, payload)).data; }
  async listSkywriterSiteCells(params = {}) { return (await this.http.get('/skywriter/site-cells', params)).data; }
  async getSkywriterSiteCell(id) { return (await this.http.get(`/skywriter/site-cells/${encodeURIComponent(id)}`)).data; }
  async createSkywriterSiteCell(payload) { return (await this.http.post('/skywriter/site-cells', payload)).data; }
  async updateSkywriterSiteCell(id, payload) { return (await this.http.patch(`/skywriter/site-cells/${encodeURIComponent(id)}`, payload)).data; }
  async enrollSkywriterSiteCell(id, payload = {}) { return (await this.http.post(`/skywriter/site-cells/${encodeURIComponent(id)}/enroll`, payload)).data; }
  async rotateSkywriterSiteCell(id, payload = {}) { return (await this.http.post(`/skywriter/site-cells/${encodeURIComponent(id)}/rotate`, payload)).data; }
  async revokeSkywriterSiteCell(id, payload = {}) { return (await this.http.post(`/skywriter/site-cells/${encodeURIComponent(id)}/revoke`, payload)).data; }
  async heartbeatSkywriterSiteCell(id, payload) { return (await this.http.post(`/skywriter/site-cells/${encodeURIComponent(id)}/heartbeat`, payload)).data; }
  async refreshSkywriterSiteCell(id, payload = {}) { return (await this.http.post(`/skywriter/site-cells/${encodeURIComponent(id)}/refresh`, payload)).data; }
  async syncSkywriterSiteCell(id, payload = {}) { return (await this.http.post(`/skywriter/site-cells/${encodeURIComponent(id)}/sync`, payload)).data; }
  async relayAckSkywriterSiteCell(id, payload) { return (await this.http.post(`/skywriter/site-cells/${encodeURIComponent(id)}/relay-ack`, payload)).data; }
  async listSkywriterSiteSnapshots(siteId) { return (await this.http.get(`/skywriter/sites/${encodeURIComponent(siteId)}/snapshots`)).data; }
  async getSkywriterSiteSnapshot(siteId, snapshotId) { return (await this.http.get(`/skywriter/sites/${encodeURIComponent(siteId)}/snapshots/${encodeURIComponent(snapshotId)}`)).data; }
  async createSkywriterSiteSnapshot(siteId, payload = {}) { return (await this.http.post(`/skywriter/sites/${encodeURIComponent(siteId)}/snapshots`, payload)).data; }
  async verifySkywriterSiteSnapshot(siteId, snapshotId, payload = {}) { return (await this.http.post(`/skywriter/sites/${encodeURIComponent(siteId)}/snapshots/${encodeURIComponent(snapshotId)}/verify`, payload)).data; }
  async listSkywriterObservations(params = {}) { return (await this.http.get('/skywriter/observations', params)).data; }
  async getSkywriterObservation(id) { return (await this.http.get(`/skywriter/observations/${encodeURIComponent(id)}`)).data; }
  async getSkywriterAuditLog(params = {}) { return (await this.http.get('/skywriter/audit-log', params)).data; }
  async getSkywriterProviderHealth() { return (await this.http.get('/skywriter/provider/health')).data; }
  async getSkywriterProviderCapabilities() { return (await this.http.get('/skywriter/provider/capabilities')).data; }
  async listSkywriterEnrollments(params = {}) { return (await this.http.get('/skywriter/enrollments', params)).data; }
  async getSkywriterEnrollment(id) { return (await this.http.get(`/skywriter/enrollments/${encodeURIComponent(id)}`)).data; }
  async createSkywriterEnrollment(payload) { return (await this.http.post('/skywriter/enrollments', payload)).data; }
  async claimSkywriterEnrollment(payload) { return (await this.http.post('/skywriter/enrollments/claim', payload)).data; }
  async rotateSkywriterEnrollment(id, payload = {}) { return (await this.http.post(`/skywriter/enrollments/${encodeURIComponent(id)}/rotate`, payload)).data; }
  async revokeSkywriterEnrollment(id, payload = {}) { return (await this.http.post(`/skywriter/enrollments/${encodeURIComponent(id)}/revoke`, payload)).data; }
  async deleteSkywriterEnrollment(id) { return (await this.http.delete(`/skywriter/enrollments/${encodeURIComponent(id)}`)).data; }
  async listSkywriterIdentityCredentials(params = {}) { return (await this.http.get('/skywriter/identity-credentials', params)).data; }
  async getSkywriterIdentityCredential(id) { return (await this.http.get(`/skywriter/identity-credentials/${encodeURIComponent(id)}`)).data; }
  async rotateSkywriterSiteCellCredential(id, payload = {}) { return (await this.http.post(`/skywriter/site-cells/${encodeURIComponent(id)}/rotate-credential`, payload)).data; }
  async revokeSkywriterSiteCellCredential(id, payload = {}) { return (await this.http.post(`/skywriter/site-cells/${encodeURIComponent(id)}/revoke-credential`, payload)).data; }
  async rotateSkywriterHostCredential(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/rotate-credential`, payload)).data; }
  async revokeSkywriterHostCredential(id, payload = {}) { return (await this.http.post(`/skywriter/hosts/${encodeURIComponent(id)}/revoke-credential`, payload)).data; }
  async getSkywriterConsoleSigningKey() { return (await this.http.get('/skywriter/console-signing-key')).data; }
  async rotateSkywriterConsoleSigningKey(payload = {}) { return (await this.http.post('/skywriter/console-signing-key/rotate', payload)).data; }
  async revokeSkywriterConsoleSigningKey(payload = {}) { return (await this.http.post('/skywriter/console-signing-key/revoke', payload)).data; }
  async getSkywriterProductionReadiness() { return (await this.http.get('/skywriter/production-readiness')).data; }
  async listSkywriterRateCards(params = {}) { return (await this.http.get('/skywriter/rate-cards', params)).data; }
  async getSkywriterRateCard(id) { return (await this.http.get(`/skywriter/rate-cards/${encodeURIComponent(id)}`)).data; }
  async createSkywriterRateCard(payload) { return (await this.http.post('/skywriter/rate-cards', payload)).data; }
  async updateSkywriterRateCard(id, payload) { return (await this.http.patch(`/skywriter/rate-cards/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterRateCard(id) { return (await this.http.delete(`/skywriter/rate-cards/${encodeURIComponent(id)}`)).data; }
  async decideSkywriterRateCardApproval(id, payload) { return (await this.http.post(`/skywriter/rate-cards/${encodeURIComponent(id)}/approval`, payload)).data; }
  async listSkywriterBillingAccounts(params = {}) { return (await this.http.get('/skywriter/billing-accounts', params)).data; }
  async getSkywriterBillingAccount(id) { return (await this.http.get(`/skywriter/billing-accounts/${encodeURIComponent(id)}`)).data; }
  async createSkywriterBillingAccount(payload) { return (await this.http.post('/skywriter/billing-accounts', payload)).data; }
  async updateSkywriterBillingAccount(id, payload) { return (await this.http.patch(`/skywriter/billing-accounts/${encodeURIComponent(id)}`, payload)).data; }
  async deleteSkywriterBillingAccount(id) { return (await this.http.delete(`/skywriter/billing-accounts/${encodeURIComponent(id)}`)).data; }
  async listSkywriterInvoiceDrafts(params = {}) { return (await this.http.get('/skywriter/invoice-drafts', params)).data; }
  async getSkywriterInvoiceDraft(id) { return (await this.http.get(`/skywriter/invoice-drafts/${encodeURIComponent(id)}`)).data; }
  async createSkywriterInvoiceDraft(payload) { return (await this.http.post('/skywriter/invoice-drafts', payload)).data; }
  async decideSkywriterInvoiceDraftApproval(id, payload) { return (await this.http.post(`/skywriter/invoice-drafts/${encodeURIComponent(id)}/approval`, payload)).data; }
  async exportSkywriterInvoiceDraft(id, payload = {}) { return (await this.http.post(`/skywriter/invoice-drafts/${encodeURIComponent(id)}/export`, payload)).data; }
  async voidSkywriterInvoiceDraft(id, payload = {}) { return (await this.http.post(`/skywriter/invoice-drafts/${encodeURIComponent(id)}/void`, payload)).data; }
  async getSkywriterBillingShowback(params = {}) { return (await this.http.get('/skywriter/billing/showback', params)).data; }
  async getSkywriterSettings() { return (await this.http.get('/skywriter/settings')).data; }
  async saveSkywriterSettings(payload) { return (await this.http.patch('/skywriter/settings', payload)).data; }
  async listSaleSailMailThreads(params = {}) { return (await this.http.get('/sale-sail/mail/threads', params)).data; }
  async getSaleSailMailThread(id) { return (await this.http.get(`/sale-sail/mail/threads/${encodeURIComponent(id)}`)).data; }
  async createSaleSailMailDraft(payload) { return (await this.http.post('/sale-sail/mail/messages', payload)).data; }
  async updateSaleSailMailDraft(id, payload) { return (await this.http.patch(`/sale-sail/mail/messages/${encodeURIComponent(id)}`, payload)).data; }
  async sendSaleSailMailMessage(id) { return (await this.http.post(`/sale-sail/mail/messages/${encodeURIComponent(id)}/send`, {})).data; }
  async retrySaleSailMailMessage(id) { return (await this.http.post(`/sale-sail/mail/messages/${encodeURIComponent(id)}/retry`, {})).data; }
  async getSaleSailColdCallingQueue() { return (await this.http.get('/sale-sail/cold-calling')).data; }
  async getSaleSailColdCallingLead(id) { return (await this.http.get(`/sale-sail/cold-calling/leads/${encodeURIComponent(id)}`)).data; }
  async postSaleSailColdCallingOutcome(id, payload) { return (await this.http.post(`/sale-sail/cold-calling/leads/${encodeURIComponent(id)}/outcome`, payload)).data; }
  async referSaleSailColdCallingLead(id, payload) { return (await this.http.post(`/sale-sail/cold-calling/leads/${encodeURIComponent(id)}/refer`, payload)).data; }
  async importSaleSailContacts(file) {
    const fd = new FormData();
    fd.append('file', file, file.name || 'contacts.csv');
    return (await this.http.upload('/sale-sail/cold-calling/import', fd)).data;
  }
}
