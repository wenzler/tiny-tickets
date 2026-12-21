/**
 * Doc Drawer page breadcrumb, manifest URL, PDF base64 and browser signing helpers.
 */
import { apiBaseUrl } from '../data/index.js';
import { escapeHtml } from '../core/dom.js';
import { t } from '../i18n/messages.js';

export function crumbsHtml(data) {
  const { node, drawer } = data;
  const parts = [`<a href="#/drawer"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('ui.drawerManifestHelpers.drawersBreadcrumb'))}</a>`, `<a href="#/drawer/drawers/${encodeURIComponent(drawer.id)}">${escapeHtml(drawer.key)} · ${escapeHtml(drawer.name)}</a>`];
  for (const crumb of node.breadcrumbs || []) {
    parts.push(crumb.type === 'page'
      ? `<a href="#/drawer/pages/${encodeURIComponent(crumb.id)}">${escapeHtml(crumb.title)}</a>`
      : `<span>${escapeHtml(crumb.title)}</span>`);
  }
  parts.push(`<span>${escapeHtml(node.title)}</span>`);
  return `<div class="tt-breadcrumb">${parts.join('<span aria-hidden="true">/</span>')}</div>`;
}

export function manifestPdfUrl(id, download = false) {
  return `${apiBaseUrl()}/drawer/manifests/${encodeURIComponent(id)}/pdf${download ? '?download=1' : ''}`;
}

export function manifestBundleUrl(id) {
  return `${apiBaseUrl()}/drawer/manifests/${encodeURIComponent(id)}/bundle`;
}

export function bytesToBase64(bytes) {
  let binary = '';
  const chunk = 0x8000;
  for (let i = 0; i < bytes.length; i += chunk) {
    binary += String.fromCharCode.apply(null, bytes.subarray(i, i + chunk));
  }
  return btoa(binary);
}

export function arrayBufferToBase64(buffer) {
  return bytesToBase64(new Uint8Array(buffer));
}

export function fileToBase64(file) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onerror = () => reject(new Error(t('ui.drawerManifestHelpers.unableToReadPdf')));
    reader.onload = () => {
      const value = String(reader.result || '');
      const comma = value.indexOf(',');
      resolve(comma >= 0 ? value.slice(comma + 1) : value);
    };
    reader.readAsDataURL(file);
  });
}

export function base64UrlToBytes(value) {
  const normalized = String(value || '').replace(/-/g, '+').replace(/_/g, '/');
  const padded = normalized + '='.repeat((4 - normalized.length % 4) % 4);
  const binary = atob(padded);
  const bytes = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i += 1) bytes[i] = binary.charCodeAt(i);
  return bytes;
}

export async function getOrCreateSigningKey() {
  const subtle = globalThis.crypto?.subtle || window.crypto?.subtle;
  if (!subtle) throw new Error(t('ui.drawerManifestHelpers.webCryptoUnavailable'));
  const storageKey = 'tt.drawer.signingKey';
  let stored = null;
  try {
    const raw = localStorage.getItem(storageKey);
    if (raw) stored = JSON.parse(raw);
  } catch (error) {
    stored = null;
  }
  if (stored?.privateJwk && stored?.publicJwk) {
    const privateKey = await subtle.importKey('jwk', stored.privateJwk, { name: 'ECDSA', namedCurve: 'P-256' }, false, ['sign']);
    return { subtle, privateKey, publicJwk: stored.publicJwk, label: stored.label || t('ui.drawerManifestHelpers.browserSigningKey') };
  }
  const pair = await subtle.generateKey({ name: 'ECDSA', namedCurve: 'P-256' }, true, ['sign', 'verify']);
  const privateJwk = await subtle.exportKey('jwk', pair.privateKey);
  const publicJwk = await subtle.exportKey('jwk', pair.publicKey);
  const key = { privateJwk, publicJwk, label: t('ui.drawerManifestHelpers.browserSigningKey') };
  try {
    localStorage.setItem(storageKey, JSON.stringify(key));
  } catch (error) {
    // Signing still works for this page load even if storage is unavailable.
  }
  return { subtle, privateKey: pair.privateKey, publicJwk, label: key.label };
}

export async function signManifestHash(manifestHash) {
  const signer = await getOrCreateSigningKey();
  const bytes = new TextEncoder().encode(String(manifestHash || ''));
  const signature = await signer.subtle.sign({ name: 'ECDSA', hash: { name: 'SHA-256' } }, signer.privateKey, bytes);
  return {
    algorithm: 'ES256',
    signatureBase64: arrayBufferToBase64(signature),
    publicKeyJwk: signer.publicJwk,
    keyLabel: signer.label,
  };
}
