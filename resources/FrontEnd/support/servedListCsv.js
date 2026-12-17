export const requiredColumns = [
    'CONTROL NUMBER', 'BIRTH DAY', 'BIRTH MONTH', 'BIRTH YEAR', 'SEX',
    'BARANGAY', 'PROVINCE', 'CITY/MUNICIPALITY', 'AMOUNT', 'DATE LAST SERVED',
    'PAYOUT SITE', 'TYPE OF ASSISTANCE', 'CHARGING',
];

export function fileProblem(file) {
    if (!file || !/\.csv$/i.test(file.name)) return 'Please upload a valid .csv file.';
    if (file.size > 10 * 1024 * 1024) return 'File exceeds the 10MB size limit.';
    return '';
}

// Read quoted fields, escaped quotes and embedded newlines without splitting records.
export function* csvRows(text) {
    let row = [];
    let cell = '';
    let quoted = false;
    for (let index = 0; index < text.length; index++) {
        const character = text[index];
        if (character === '"') {
            if (quoted && text[index + 1] === '"') { cell += '"'; index++; }
            else quoted = !quoted;
        } else if (!quoted && character === ',') {
            row.push(cell); cell = '';
        } else if (!quoted && (character === '\n' || character === '\r')) {
            if (character === '\r' && text[index + 1] === '\n') index++;
            yield [...row, cell]; row = []; cell = '';
        } else cell += character;
    }
    if (quoted) throw new Error('The CSV contains an unclosed quoted field. Please correct the file and try again.');
    if (cell || row.length) yield [...row, cell];
}

export async function validateCsv(file) {
    const problem = fileProblem(file);
    if (problem) return problem;
    const text = (await file.text()).replace(/^\uFEFF/, '');
    if (!text.trim()) return 'The uploaded CSV file has no records to import.';
    const rows = csvRows(text);
    const header = rows.next().value || [];
    const columns = header.map((column) => column.trim().toUpperCase());
    const missing = requiredColumns.filter((column) => !columns.includes(column));
    if (missing.length) return `Required columns are missing or misspelled: ${missing.join(', ')}.`;
    let hasRecords = false;
    for (const row of rows) {
        if (row.some((cell) => cell.trim())) hasRecords = true;
    }
    return hasRecords ? '' : 'The uploaded CSV file has no records to import.';
}
