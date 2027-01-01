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

  async oidcStart(tenant, returnTo = '') {
    return (await this.http.get('/auth/oidc/start', { tenant, returnTo })).data;
  }

  // --- Data-driven form templates ----------------------------------------
  async getForm(name, { fresh = false } = {}) {
    if (!fresh && this.formCache.has(name)) {
      return this.formCache.get(name);
    }
    const template = (await this.http.get(`/meta/forms/${encodeURIComponent(name)}`)).data;
    this.formCache.set(name, template);
    return template;
  }

  // --- Post-closure feedback (public tokenised route) ----------------------
  async getFeedback(token) { return (await this.http.get(`/feedback/${encodeURIComponent(token)}`)).data; }
  async submitFeedback(token, payload) { return (await this.http.post(`/feedback/${encodeURIComponent(token)}`, payload)).data; }

  // --- Knowledge (public tokenised feedback routes) -----------------------
  async getPublicKnowledgeFeedback(token) { return (await this.http.get(`/public/knowledge-feedback/${encodeURIComponent(token)}`)).data; }
  async submitPublicKnowledgeFeedback(token, payload) { return (await this.http.post(`/public/knowledge-feedback/${encodeURIComponent(token)}`, payload)).data; }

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
