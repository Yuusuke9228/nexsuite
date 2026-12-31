/**
 * CSV template出力 / CSV import 共通ヘルパー
 */
const CsvTools = (function () {
    function downloadTextFile(filename, content, mimeType = 'text/csv;charset=utf-8;') {
        const blob = new Blob([content], { type: mimeType });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = filename || 'export.csv';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(url);
    }

    async function downloadTemplate(target) {
        const result = await API.call('csv-template', 'GET', { target });
        if (!result || !result.csv) {
            throw new Error('CSV templateの取得に失敗しました。');
        }
        downloadTextFile(result.filename || `${target}.csv`, result.csv);
        return result;
    }

    async function importFile(target, file) {
        if (!file) {
            throw new Error('CSVSelect a file.');
        }

        const formData = new FormData();
        formData.append('target', target);
        formData.append('file', file);
        return API.uploadFile('csv-import', formData);
    }

    function buildImportSummary(result) {
        const lines = [];
        if (result?.message) {
            lines.push(result.message);
        }
        if (result?.processed_count !== undefined) {
            lines.push(`処理subject数: ${Number(result.processed_count || 0)}`);
        }
        if (result?.created_count !== undefined) {
            lines.push(`新規: ${Number(result.created_count || 0)}`);
        }
        if (result?.updated_count !== undefined) {
            lines.push(`update: ${Number(result.updated_count || 0)}`);
        }
        if (result?.item_sync_count !== undefined) {
            lines.push(`項目反映: ${Number(result.item_sync_count || 0)}`);
        }
        if (Array.isArray(result?.generated_passwords) && result.generated_passwords.length) {
            lines.push(`automatic generationパスワード: ${result.generated_passwords.length}`);
        }
        return lines.join('\n');
    }

    return {
        downloadTextFile,
        downloadTemplate,
        importFile,
        buildImportSummary
    };
})();
