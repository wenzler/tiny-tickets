/**
 * Shared pricing-line formatting for catalogue, Work Plaza and Sale Sail.
 * API pricing lines stay raw structured values; pages call these helpers.
 */
export function pricingLinesForItem(item) {
  if (!item || typeof item !== 'object') return [];
  if (Array.isArray(item.pricing) && item.pricing.length) return item.pricing;
  if (item.cost !== null && item.cost !== undefined && item.cost !== '') {
    return [{
      unit: 'currency',
      amount: Number(item.cost),
      cadence: item.billingModel === 'subscription' ? 'monthly' : 'one_time',
      perSeat: false,
      currency: item.currency || '',
    }];
  }
  return [];
}

export function formatPricingLine(line = {}) {
  const amount = Number(line.amount);
  const amountLabel = Number.isFinite(amount)
    ? (Number.isInteger(amount) ? String(amount) : String(Number(amount.toFixed(2))))
    : String(line.amount ?? '');
  const unitLabel = line.unit === 'token'
    ? `${amountLabel} token${amount === 1 ? '' : 's'}`
    : `${amountLabel} ${line.currency || ''}`.trim();
  const seatLabel = line.perSeat ? ' / seat' : '';
  const cadenceLabel = line.cadence === 'monthly' ? ' / month' : ' one-time';
  return `${unitLabel}${seatLabel}${cadenceLabel}`;
}

export function formatPricingLines(lines = []) {
  return (Array.isArray(lines) ? lines : []).map(formatPricingLine).join(' + ');
}

export function formatItemPricing(item) {
  const lines = pricingLinesForItem(item);
  return lines.length ? formatPricingLines(lines) : '-';
}
