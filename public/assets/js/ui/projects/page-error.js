import { renderPluginLoadError as renderDirectPluginLoadError, pageErrorHtml, errorStatus, renderErrorPage } from '../page-error.js';
import { hasProjectSlotContext } from './shell.js';

export { pageErrorHtml, errorStatus, renderErrorPage };

export function renderPluginLoadError(navCtx, error, options = {}) {
  if (hasProjectSlotContext()) {
    throw error;
  }
  return renderDirectPluginLoadError(navCtx, error, options);
}
