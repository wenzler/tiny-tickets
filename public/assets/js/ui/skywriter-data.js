/**
 * Data adapter for Skywriter slot components. Fleet/compute/resource calls are
 * routed through the framework projected method client, while any not-yet-ported
 * Skywriter method falls back to the legacy dataSource boundary until #144.
 */
import { dataSource as realDataSource } from '../data/index.js';

const CALLS = {
  allocateSkywriterIp: {"verb":"POST","path":"/skywriter/ip-allocations","args":["payload"]},
  attachSkywriterVmNetwork: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/networks","args":["id","payload"]},
  attachSkywriterVmVolume: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/volumes","args":["id","payload"]},
  cloneSkywriterVm: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/clone","args":["id","payload"]},
  cloneSkywriterVmFromTemplate: {"verb":"POST","path":"/skywriter/templates/{id}/clone","args":["id","payload"]},
  cloneSkywriterVolume: {"verb":"POST","path":"/skywriter/volumes/{id}/clone","args":["id","payload"]},
  convertSkywriterVmToTemplate: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/template","args":["id","payload"]},
  createSkywriterCluster: {"verb":"POST","path":"/skywriter/clusters","args":["payload"]},
  createSkywriterFabricProfile: {"verb":"POST","path":"/skywriter/fabric-profiles","args":["payload"]},
  createSkywriterGuestImage: {"verb":"POST","path":"/skywriter/guest-images","args":["payload"]},
  createSkywriterHost: {"verb":"POST","path":"/skywriter/hosts","args":["payload"]},
  createSkywriterHostConfig: {"verb":"POST","path":"/skywriter/host-configs","args":["payload"]},
  createSkywriterHostImage: {"verb":"POST","path":"/skywriter/host-images","args":["payload"]},
  createSkywriterIso: {"verb":"POST","path":"/skywriter/isos","args":["payload"]},
  createSkywriterNetwork: {"verb":"POST","path":"/skywriter/networks","args":["payload"]},
  createSkywriterNetworkAcl: {"verb":"POST","path":"/skywriter/network-acls","args":["payload"]},
  createSkywriterQuota: {"verb":"POST","path":"/skywriter/quotas","args":["payload"]},
  createSkywriterSite: {"verb":"POST","path":"/skywriter/sites","args":["payload"]},
  createSkywriterSiteCell: {"verb":"POST","path":"/skywriter/site-cells","args":["payload"]},
  createSkywriterSiteSnapshot: {"verb":"POST","path":"/skywriter/sites/{siteId}/snapshots","args":["siteId","payload"]},
  createSkywriterSnapshot: {"verb":"POST","path":"/skywriter/snapshots","args":["payload"]},
  createSkywriterStorageCluster: {"verb":"POST","path":"/skywriter/storage-clusters","args":["payload"]},
  createSkywriterStoragePool: {"verb":"POST","path":"/skywriter/storage-pools","args":["payload"]},
  createSkywriterSubnet: {"verb":"POST","path":"/skywriter/subnets","args":["payload"]},
  createSkywriterTemplate: {"verb":"POST","path":"/skywriter/templates","args":["payload"]},
  createSkywriterVm: {"verb":"POST","path":"/skywriter/virtual-machines","args":["payload"]},
  createSkywriterVmPool: {"verb":"POST","path":"/skywriter/vm-pools","args":["payload"]},
  createSkywriterVmSpec: {"verb":"POST","path":"/skywriter/vm-specs","args":["payload"]},
  createSkywriterVolume: {"verb":"POST","path":"/skywriter/volumes","args":["payload"]},
  deleteSkywriterCluster: {"verb":"DELETE","path":"/skywriter/clusters/{id}","args":["id"]},
  deleteSkywriterFabricProfile: {"verb":"DELETE","path":"/skywriter/fabric-profiles/{id}","args":["id"]},
  deleteSkywriterGuestImage: {"verb":"DELETE","path":"/skywriter/guest-images/{id}","args":["id"]},
  deleteSkywriterHost: {"verb":"DELETE","path":"/skywriter/hosts/{id}","args":["id"]},
  deleteSkywriterHostConfig: {"verb":"DELETE","path":"/skywriter/host-configs/{id}","args":["id"]},
  deleteSkywriterHostImage: {"verb":"DELETE","path":"/skywriter/host-images/{id}","args":["id"]},
  deleteSkywriterIpAllocation: {"verb":"DELETE","path":"/skywriter/ip-allocations/{id}","args":["id","payload"]},
  deleteSkywriterIso: {"verb":"DELETE","path":"/skywriter/isos/{id}","args":["id"]},
  deleteSkywriterNetwork: {"verb":"DELETE","path":"/skywriter/networks/{id}","args":["id","payload"]},
  deleteSkywriterNetworkAcl: {"verb":"DELETE","path":"/skywriter/network-acls/{id}","args":["id"]},
  deleteSkywriterQuota: {"verb":"DELETE","path":"/skywriter/quotas/{id}","args":["id"]},
  deleteSkywriterSite: {"verb":"DELETE","path":"/skywriter/sites/{id}","args":["id"]},
  deleteSkywriterSnapshot: {"verb":"DELETE","path":"/skywriter/snapshots/{id}","args":["id","payload"]},
  deleteSkywriterStorageCluster: {"verb":"DELETE","path":"/skywriter/storage-clusters/{id}","args":["id"]},
  deleteSkywriterStoragePool: {"verb":"DELETE","path":"/skywriter/storage-pools/{id}","args":["id","payload"]},
  deleteSkywriterSubnet: {"verb":"DELETE","path":"/skywriter/subnets/{id}","args":["id","payload"]},
  deleteSkywriterTemplate: {"verb":"DELETE","path":"/skywriter/templates/{id}","args":["id","payload"]},
  deleteSkywriterVm: {"verb":"DELETE","path":"/skywriter/virtual-machines/{id}","args":["id","payload"]},
  deleteSkywriterVmPool: {"verb":"DELETE","path":"/skywriter/vm-pools/{id}","args":["id"]},
  deleteSkywriterVmSpec: {"verb":"DELETE","path":"/skywriter/vm-specs/{id}","args":["id"]},
  deleteSkywriterVolume: {"verb":"DELETE","path":"/skywriter/volumes/{id}","args":["id","payload"]},
  detachSkywriterVmNetwork: {"verb":"DELETE","path":"/skywriter/virtual-machines/{id}/networks/{networkId}","args":["id","networkId"]},
  detachSkywriterVmVolume: {"verb":"DELETE","path":"/skywriter/virtual-machines/{id}/volumes/{volumeId}","args":["id","volumeId"]},
  drainSkywriterHost: {"verb":"POST","path":"/skywriter/hosts/{id}/drain","args":["id","payload"]},
  endSkywriterConsoleSession: {"verb":"POST","path":"/skywriter/console-sessions/{id}/end","args":["id"]},
  enrollSkywriterHost: {"verb":"POST","path":"/skywriter/hosts/{id}/enroll","args":["id","payload"]},
  enrollSkywriterSiteCell: {"verb":"POST","path":"/skywriter/site-cells/{id}/enroll","args":["id","payload"]},
  evacuateSkywriterHost: {"verb":"POST","path":"/skywriter/hosts/{id}/evacuate","args":["id","payload"]},
  evacuateSkywriterVm: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/evacuate","args":["id","payload"]},
  evaluateSkywriterQuota: {"verb":"POST","path":"/skywriter/quotas/{id}/evaluate","args":["id","payload"]},
  fenceSkywriterHost: {"verb":"POST","path":"/skywriter/hosts/{id}/fence","args":["id","payload"]},
  fenceSkywriterSite: {"verb":"POST","path":"/skywriter/sites/{id}/fence","args":["id","payload"]},
  getSkywriterCluster: {"verb":"GET","path":"/skywriter/clusters/{id}","args":["id"]},
  getSkywriterConsoleSession: {"verb":"GET","path":"/skywriter/console-sessions/{id}","args":["id"]},
  getSkywriterFabricProfile: {"verb":"GET","path":"/skywriter/fabric-profiles/{id}","args":["id"]},
  getSkywriterGuestImage: {"verb":"GET","path":"/skywriter/guest-images/{id}","args":["id"]},
  getSkywriterHost: {"verb":"GET","path":"/skywriter/hosts/{id}","args":["id"]},
  getSkywriterHostConfig: {"verb":"GET","path":"/skywriter/host-configs/{id}","args":["id"]},
  getSkywriterHostImage: {"verb":"GET","path":"/skywriter/host-images/{id}","args":["id"]},
  getSkywriterIpAllocation: {"verb":"GET","path":"/skywriter/ip-allocations/{id}","args":["id"]},
  getSkywriterIso: {"verb":"GET","path":"/skywriter/isos/{id}","args":["id"]},
  getSkywriterNetwork: {"verb":"GET","path":"/skywriter/networks/{id}","args":["id"]},
  getSkywriterNetworkAcl: {"verb":"GET","path":"/skywriter/network-acls/{id}","args":["id"]},
  getSkywriterOverview: {"verb":"GET","path":"/skywriter/overview","args":[]},
  getSkywriterQuota: {"verb":"GET","path":"/skywriter/quotas/{id}","args":["id"]},
  getSkywriterSite: {"verb":"GET","path":"/skywriter/sites/{id}","args":["id"]},
  getSkywriterSiteCell: {"verb":"GET","path":"/skywriter/site-cells/{id}","args":["id"]},
  getSkywriterSiteSnapshot: {"verb":"GET","path":"/skywriter/sites/{siteId}/snapshots/{snapshotId}","args":["siteId","snapshotId"]},
  getSkywriterSnapshot: {"verb":"GET","path":"/skywriter/snapshots/{id}","args":["id"]},
  getSkywriterStorageCluster: {"verb":"GET","path":"/skywriter/storage-clusters/{id}","args":["id"]},
  getSkywriterStoragePool: {"verb":"GET","path":"/skywriter/storage-pools/{id}","args":["id"]},
  getSkywriterSubnet: {"verb":"GET","path":"/skywriter/subnets/{id}","args":["id"]},
  getSkywriterTemplate: {"verb":"GET","path":"/skywriter/templates/{id}","args":["id"]},
  getSkywriterVm: {"verb":"GET","path":"/skywriter/virtual-machines/{id}","args":["id"]},
  getSkywriterVmPool: {"verb":"GET","path":"/skywriter/vm-pools/{id}","args":["id"]},
  getSkywriterVmSpec: {"verb":"GET","path":"/skywriter/vm-specs/{id}","args":["id"]},
  getSkywriterVolume: {"verb":"GET","path":"/skywriter/volumes/{id}","args":["id"]},
  heartbeatSkywriterSiteCell: {"verb":"POST","path":"/skywriter/site-cells/{id}/heartbeat","args":["id","payload"]},
  linkSkywriterHostCmdb: {"verb":"POST","path":"/skywriter/hosts/{id}/cmdb-link","args":["id","payload"]},
  linkSkywriterVmCmdb: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/cmdb-link","args":["id","payload"]},
  listSkywriterClusters: {"verb":"GET","path":"/skywriter/clusters","args":["params"]},
  listSkywriterCmdbLinks: {"verb":"GET","path":"/skywriter/cmdb-links","args":["params"]},
  listSkywriterConsoleSessions: {"verb":"GET","path":"/skywriter/console-sessions","args":["params"]},
  listSkywriterFabricProfiles: {"verb":"GET","path":"/skywriter/fabric-profiles","args":["params"]},
  listSkywriterGuestImages: {"verb":"GET","path":"/skywriter/guest-images","args":["params"]},
  listSkywriterHostConfigs: {"verb":"GET","path":"/skywriter/host-configs","args":["params"]},
  listSkywriterHostImages: {"verb":"GET","path":"/skywriter/host-images","args":["params"]},
  listSkywriterHosts: {"verb":"GET","path":"/skywriter/hosts","args":["params"]},
  listSkywriterIpAllocations: {"verb":"GET","path":"/skywriter/ip-allocations","args":["params"]},
  listSkywriterIsos: {"verb":"GET","path":"/skywriter/isos","args":["params"]},
  listSkywriterNetworkAcls: {"verb":"GET","path":"/skywriter/network-acls","args":["params"]},
  listSkywriterNetworks: {"verb":"GET","path":"/skywriter/networks","args":["params"]},
  listSkywriterQuotas: {"verb":"GET","path":"/skywriter/quotas","args":["params"]},
  listSkywriterSiteCells: {"verb":"GET","path":"/skywriter/site-cells","args":["params"]},
  listSkywriterSiteSnapshots: {"verb":"GET","path":"/skywriter/sites/{siteId}/snapshots","args":["siteId"]},
  listSkywriterSites: {"verb":"GET","path":"/skywriter/sites","args":["params"]},
  listSkywriterSnapshots: {"verb":"GET","path":"/skywriter/snapshots","args":["params"]},
  listSkywriterStorageClusters: {"verb":"GET","path":"/skywriter/storage-clusters","args":["params"]},
  listSkywriterStoragePools: {"verb":"GET","path":"/skywriter/storage-pools","args":["params"]},
  listSkywriterSubnets: {"verb":"GET","path":"/skywriter/subnets","args":["params"]},
  listSkywriterTemplates: {"verb":"GET","path":"/skywriter/templates","args":["params"]},
  listSkywriterVmPools: {"verb":"GET","path":"/skywriter/vm-pools","args":["params"]},
  listSkywriterVmSpecs: {"verb":"GET","path":"/skywriter/vm-specs","args":["params"]},
  listSkywriterVms: {"verb":"GET","path":"/skywriter/virtual-machines","args":["params"]},
  listSkywriterVolumes: {"verb":"GET","path":"/skywriter/volumes","args":["params"]},
  migrateSkywriterVm: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/migrate","args":["id","payload"]},
  previewSkywriterCloudInit: {"verb":"POST","path":"/skywriter/cloud-init/preview","args":["payload"]},
  rebalanceSkywriterCluster: {"verb":"POST","path":"/skywriter/clusters/{id}/rebalance","args":["id","payload"]},
  reconcileSkywriterHostCmdb: {"verb":"POST","path":"/skywriter/hosts/{id}/cmdb-reconcile","args":["id","payload"]},
  reconcileSkywriterVmCmdb: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/cmdb-reconcile","args":["id","payload"]},
  refreshSkywriterSiteCell: {"verb":"POST","path":"/skywriter/site-cells/{id}/refresh","args":["id","payload"]},
  reimageSkywriterHost: {"verb":"POST","path":"/skywriter/hosts/{id}/reimage","args":["id","payload"]},
  relayAckSkywriterSiteCell: {"verb":"POST","path":"/skywriter/site-cells/{id}/relay-ack","args":["id","payload"]},
  releaseSkywriterIp: {"verb":"POST","path":"/skywriter/ip-allocations/{id}/release","args":["id","payload"]},
  replaceSkywriterHost: {"verb":"POST","path":"/skywriter/hosts/{id}/replace","args":["id","payload"]},
  requestSkywriterConsole: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/console","args":["id","payload"]},
  restartSkywriterVm: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/restart","args":["id","payload"]},
  resumeSkywriterHost: {"verb":"POST","path":"/skywriter/hosts/{id}/resume","args":["id","payload"]},
  retireSkywriterHost: {"verb":"POST","path":"/skywriter/hosts/{id}/retire","args":["id","payload"]},
  revokeSkywriterSiteCell: {"verb":"POST","path":"/skywriter/site-cells/{id}/revoke","args":["id","payload"]},
  rotateSkywriterSiteCell: {"verb":"POST","path":"/skywriter/site-cells/{id}/rotate","args":["id","payload"]},
  snapshotSkywriterVm: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/snapshot","args":["id","payload"]},
  startSkywriterConsoleSession: {"verb":"POST","path":"/skywriter/console-sessions/{id}/start","args":["id","payload"]},
  startSkywriterVm: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/start","args":["id","payload"]},
  stopSkywriterVm: {"verb":"POST","path":"/skywriter/virtual-machines/{id}/stop","args":["id","payload"]},
  syncSkywriterSiteCell: {"verb":"POST","path":"/skywriter/site-cells/{id}/sync","args":["id","payload"]},
  transitionSkywriterHost: {"verb":"POST","path":"/skywriter/hosts/{id}/transition","args":["id","payload"]},
  unfenceSkywriterHost: {"verb":"POST","path":"/skywriter/hosts/{id}/unfence","args":["id","payload"]},
  unfenceSkywriterSite: {"verb":"POST","path":"/skywriter/sites/{id}/unfence","args":["id","payload"]},
  unlinkSkywriterHostCmdb: {"verb":"DELETE","path":"/skywriter/hosts/{id}/cmdb-link","args":["id"]},
  unlinkSkywriterVmCmdb: {"verb":"DELETE","path":"/skywriter/virtual-machines/{id}/cmdb-link","args":["id"]},
  updateSkywriterCluster: {"verb":"PATCH","path":"/skywriter/clusters/{id}","args":["id","payload"]},
  updateSkywriterFabricProfile: {"verb":"PATCH","path":"/skywriter/fabric-profiles/{id}","args":["id","payload"]},
  updateSkywriterGuestImage: {"verb":"PATCH","path":"/skywriter/guest-images/{id}","args":["id","payload"]},
  updateSkywriterHost: {"verb":"PATCH","path":"/skywriter/hosts/{id}","args":["id","payload"]},
  updateSkywriterHostConfig: {"verb":"PATCH","path":"/skywriter/host-configs/{id}","args":["id","payload"]},
  updateSkywriterHostImage: {"verb":"PATCH","path":"/skywriter/host-images/{id}","args":["id","payload"]},
  updateSkywriterIso: {"verb":"PATCH","path":"/skywriter/isos/{id}","args":["id","payload"]},
  updateSkywriterNetwork: {"verb":"PATCH","path":"/skywriter/networks/{id}","args":["id","payload"]},
  updateSkywriterNetworkAcl: {"verb":"PATCH","path":"/skywriter/network-acls/{id}","args":["id","payload"]},
  updateSkywriterQuota: {"verb":"PATCH","path":"/skywriter/quotas/{id}","args":["id","payload"]},
  updateSkywriterSite: {"verb":"PATCH","path":"/skywriter/sites/{id}","args":["id","payload"]},
  updateSkywriterSiteCell: {"verb":"PATCH","path":"/skywriter/site-cells/{id}","args":["id","payload"]},
  updateSkywriterStorageCluster: {"verb":"PATCH","path":"/skywriter/storage-clusters/{id}","args":["id","payload"]},
  updateSkywriterStoragePool: {"verb":"PATCH","path":"/skywriter/storage-pools/{id}","args":["id","payload"]},
  updateSkywriterSubnet: {"verb":"PATCH","path":"/skywriter/subnets/{id}","args":["id","payload"]},
  updateSkywriterTemplate: {"verb":"PATCH","path":"/skywriter/templates/{id}","args":["id","payload"]},
  updateSkywriterVm: {"verb":"PATCH","path":"/skywriter/virtual-machines/{id}","args":["id","payload"]},
  updateSkywriterVmPool: {"verb":"PATCH","path":"/skywriter/vm-pools/{id}","args":["id","payload"]},
  updateSkywriterVmSpec: {"verb":"PATCH","path":"/skywriter/vm-specs/{id}","args":["id","payload"]},
  updateSkywriterVolume: {"verb":"PATCH","path":"/skywriter/volumes/{id}","args":["id","payload"]},
  verifySkywriterSiteSnapshot: {"verb":"POST","path":"/skywriter/sites/{siteId}/snapshots/{snapshotId}/verify","args":["siteId","snapshotId","payload"]},
};

let activeApi = null;

export function setSkywriterDataContext(api) {
  activeApi = api || null;
}

export function clearSkywriterDataContext() {
  activeApi = null;
}

function escapeRegExp(value) {
  return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function methodRegex(path) {
  const names = [];
  const source = String(path || '').split('/').map((part) => {
    const match = /^\{([A-Za-z0-9_]+)\}$/.exec(part);
    if (match) {
      names.push(match[1]);
      return '([^/]+)';
    }
    return escapeRegExp(part);
  }).join('/');
  return { regex: new RegExp('^' + source + '$'), names };
}

function resolveProjectedMethod(api, verb, path) {
  const app = api?.methodClient?.projection?.apps?.skywriter;
  if (!app || !app.objects) return null;
  for (const object of Object.values(app.objects)) {
    for (const method of Object.values(object?.methods || {})) {
      if (String(method?.httpMethod || '').toUpperCase() !== verb) continue;
      const matcher = methodRegex(method.path);
      const match = matcher.regex.exec(path);
      if (!match) continue;
      const params = {};
      matcher.names.forEach((name, index) => { params[name] = decodeURIComponent(match[index + 1] || ''); });
      return { objectId: object.id, method, params };
    }
  }
  return null;
}

async function invokeProjected(api, name, args) {
  const call = CALLS[name];
  if (!call) return { handled: false };
  const argsObj = {};
  (call.args || []).forEach((argName, index) => { argsObj[argName] = args[index]; });
  let path = '/api' + String(call.path || '').replace(/^\/api/, '');
  path = path.replace(/\{([A-Za-z0-9_]+)\}/g, (_, key) => encodeURIComponent(String(argsObj[key] ?? '')));
  const query = call.verb === 'GET' && Array.isArray(call.args) && call.args.includes('params') ? (argsObj.params || {}) : {};
  let body;
  if (call.verb !== 'GET' && call.verb !== 'HEAD') {
    if (Array.isArray(call.args) && call.args.includes('payload')) {
      body = argsObj.payload === undefined ? {} : argsObj.payload;
    } else if (Array.isArray(call.args) && call.args[call.args.length - 1] === 'payload') {
      body = argsObj.payload === undefined ? {} : argsObj.payload;
    } else {
      body = {};
    }
  }
  const resolved = resolveProjectedMethod(api, call.verb, path);
  if (!resolved) return { handled: false };
  const payload = await api.methodClient.invoke('skywriter', resolved.objectId, resolved.method.operation, {
    params: resolved.params,
    query,
    ...(body !== undefined ? { body } : {}),
  });
  const data = payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data') ? payload.data : payload;
  return { handled: true, data };
}

export const skywriterDataSource = new Proxy({}, {
  get(_target, prop) {
    if (typeof prop !== 'string') return undefined;
    return async (...args) => {
      if (activeApi && CALLS[prop]) {
        const result = await invokeProjected(activeApi, prop, args);
        if (result.handled) return result.data;
      }
      const fallback = realDataSource[prop];
      if (typeof fallback !== 'function') {
        throw new Error('Unknown Skywriter data source method: ' + prop);
      }
      return fallback.apply(realDataSource, args);
    };
  },
});
