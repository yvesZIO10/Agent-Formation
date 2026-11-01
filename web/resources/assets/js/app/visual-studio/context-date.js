export function contextDate(value) {
    if (value === null || value === undefined || value === '') return null;
    // DateTimeResource serializes API dates as Unix seconds; legacy snapshots use ISO strings.
    const date = new Date(typeof value === 'number' ? value * 1000 : value);
    return Number.isNaN(date.getTime()) ? null : date;
}
