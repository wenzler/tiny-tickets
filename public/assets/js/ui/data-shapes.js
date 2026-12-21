/** Shared API payload normalisers for table endpoints. */
export function normalizePagedRows(data, bucket = null) {
  const rows = Array.isArray(data?.rows)
    ? data.rows
    : Array.isArray(data?.items)
      ? data.items
      : (bucket && Array.isArray(data?.[bucket]) ? data[bucket] : []);
  return { total: typeof data?.total === 'number' ? data.total : rows.length, rows };
}
