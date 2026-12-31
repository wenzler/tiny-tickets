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

  async callAppMethod({ httpMethod = 'GET', path, params = {}, query = {}, body = undefined, responseType = 'json' } = {}) {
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
    if (typeof FormData !== 'undefined' && body instanceof FormData) {
      return this.http.upload(resolved.slice(4), body, { query: transportQuery });
    }
    if (responseType === 'download') {
      return { data: await this.http.download(resolved.slice(4), { query: transportQuery }) };
    }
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

  // --- Data-driven form templates ----------------------------------------
  async getForm(name, { fresh = false } = {}) {
    if (!fresh && this.formCache.has(name)) {
      return this.formCache.get(name);
    }
    const template = (await this.http.get(`/meta/forms/${encodeURIComponent(name)}`)).data;
    this.formCache.set(name, template);
    return template;
  }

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

  // --- Post-closure feedback (public tokenised route) ----------------------
  async getFeedback(token) { return (await this.http.get(`/feedback/${encodeURIComponent(token)}`)).data; }
  async submitFeedback(token, payload) { return (await this.http.post(`/feedback/${encodeURIComponent(token)}`, payload)).data; }

  // --- Knowledge (public tokenised feedback routes) -----------------------
  async getPublicKnowledgeFeedback(token) { return (await this.http.get(`/public/knowledge-feedback/${encodeURIComponent(token)}`)).data; }
  async submitPublicKnowledgeFeedback(token, payload) { return (await this.http.post(`/public/knowledge-feedback/${encodeURIComponent(token)}`, payload)).data; }

  async listWorkspacePlugins() { return (await this.http.get('/workspace/plugins')).data; }
  async updateWorkspacePlugin(id, enabled) { return (await this.http.patch(`/workspace/plugins/${encodeURIComponent(id)}`, { enabled })).data; }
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

  // --- Privacy (public trust-centre routes) -------------------------------
  async unsubscribe(token) {
    return (await this.http.post('/privacy/unsubscribe', { token })).data;
  }
  async getPrivacyRequestOptions(params = {}) { return (await this.http.get('/privacy/request-options', params)).data; }
  async submitPrivacyRequest(payload) { return (await this.http.post('/privacy/requests', payload)).data; }
  async getPrivacyRequestStatus(token) { return (await this.http.get('/privacy/requests/status', { token })).data; }
  async verifyPrivacyRequest(token) { return (await this.http.post('/privacy/requests/verify', { token })).data; }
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
