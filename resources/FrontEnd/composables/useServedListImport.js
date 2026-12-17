import { ref } from 'vue';
import { importServedList } from '../data/servedLists.js';
import { fileProblem, validateCsv } from '../support/servedListCsv.js';

export function useServedListImport(form, program) {
    const isUploading = ref(false);
    const importMessage = ref('');
    const importFailed = ref(false);
    const errorReport = ref('');

    function onFileChosen(event) {
        if (isUploading.value) return;
        const file = event?.target?.files?.[0];
        if (!file) return;
        const problem = fileProblem(file);
        form.value.file = problem ? null : file;
        importMessage.value = problem;
        importFailed.value = Boolean(problem);
        errorReport.value = '';
    }

    async function uploadServedList() {
        if (isUploading.value) return;
        const details = form.value;
        if (!details.programType || !details.province || !details.municipality || !details.barangay) {
            importFailed.value = true;
            importMessage.value = 'Select a program type, province, municipality and barangay.';
            return;
        }
        isUploading.value = true;
        importMessage.value = '';
        importFailed.value = false;
        errorReport.value = '';
        try {
            if (program === 'ECT' && !details.disasterName?.trim()) {
                throw new Error('Select or enter a disaster name.');
            }
            const problem = await validateCsv(details.file);
            if (problem) throw new Error(problem);
            const result = await importServedList({
                ...details, program, disasterType: details.disasterName || '',
            });
            if (!result.ok) throw new Error(result.message);
            const failed = result.rowsSkipped ?? Math.max(0, result.rowsRead - result.rowsImported);
            importMessage.value = `Imported ${result.rowsImported} records successfully; ${failed} rows failed.`;
            if (failed) {
                const reasons = result.skipped || [];
                const lines = [
                    `File: ${details.file.name}`,
                    `Imported: ${result.rowsImported}; failed: ${failed}`,
                    ...reasons,
                ];
                if (failed > reasons.length) lines.push(`Only ${reasons.length} of ${failed} error details were returned by the server.`);
                errorReport.value = lines.join('\r\n');
            }
            details.file = null;
        } catch (error) {
            importFailed.value = true;
            importMessage.value = error.message || 'The import could not be completed. Please try again.';
        } finally {
            isUploading.value = false;
        }
    }

    return { isUploading, importMessage, importFailed, errorReport, onFileChosen, uploadServedList };
}
