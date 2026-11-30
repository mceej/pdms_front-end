<template>
  <section class="server-list-view">
    <div class="server-list-heading">
      <div>
        <span class="eyebrow">Import New Served List</span>
        <h2>Served List</h2>
      </div>
      <span>as of {{ currentTime }}</span>
    </div>

    <form class="served-list-form" :aria-busy="isUploading" @submit.prevent="emit('upload-served-list')">
      <fieldset :disabled="isUploading" class="import-fields">
        <label v-if="isEctImport" class="served-field served-disaster-field">
          <span>Disaster Name</span>
          <AutoComplete
            :model-value="servedListForm.disasterName"
            :disabled="isUploading"
            :suggestions="filteredDisasterNameOptions"
            dropdown
            placeholder="Select disaster name"
            @complete="searchDisasterNames"
            @update:model-value="setDisasterName"
            @blur="addDisasterName"
          />
        </label>

        <label class="served-field">
          <span>Program Type</span>
          <Select
            v-model="servedListForm.programType"
            :disabled="isUploading"
            :options="isEctImport ? [{ label: 'ECT', value: 'ECT' }] : programTypeOptions"
            option-label="label"
            option-value="value"
            placeholder="Select program type"
          />
        </label>

        <ServedListLocations :form="servedListForm" :disabled="isUploading" />

        <div class="served-field">
          <span>Upload File</span>
          <span class="file-dropzone" @dragover.prevent @drop.prevent="onDrop">
            <i class="pi pi-upload"></i>
            <span>{{ servedListForm.file?.name || 'Choose a CSV file' }}</span>
            <small v-if="servedListForm.file">{{ formatFileSize(servedListForm.file.size) }}</small>
            <small>Choose or drag a CSV file here (up to 10 MB)</small>
            <input ref="fileInput" :disabled="isUploading" accept=".csv,text/csv" type="file" aria-label="Choose a CSV file" @change="onFileChange" />
            <Button
              v-if="servedListForm.file"
              type="button"
              icon="pi pi-times"
              class="remove-file"
              aria-label="Remove selected file"
              title="Remove selected file"
              :disabled="isUploading"
              rounded
              text
              @click.stop="removeFile"
            />
          </span>
        </div>

        <p v-if="servedListMessage" role="status" aria-live="polite" :class="['served-list-message', { error: servedListError }]">{{ servedListMessage }}</p>

        <a v-if="errorReport" :href="reportUrl" download="served-list-errors.txt">Download error report</a>

        <div class="served-list-actions">
          <Button
            type="submit"
            :label="isUploading ? 'Uploading...' : 'Upload'"
            :disabled="!canUpload"
          />
        </div>
      </fieldset>
    </form>

    <div class="table-panel served-list-table-panel">
      <div class="table-header served-list-table-header">
        <span>Imported Served Lists</span>
        <label class="history-scope">
          <input v-model="onlyMyImports" type="checkbox" />
          Only my imports
        </label>
        <div class="served-list-date-filter">
          <span>{{ appliedServedListDateLabel }}</span>
          <div class="date-range-inputs">
            <div :class="['date-field', { empty: !servedListDateFrom }]">
              <span class="date-placeholder">From</span>
              <input
                :value="servedListDateFrom"
                type="date"
                aria-label="Filter served lists from date"
                :max="servedListDateTo || undefined"
                @change="emit('update:servedListDateFrom', $event.target.value)"
              />
            </div>
            <div :class="['date-field', { empty: !servedListDateTo }]">
              <span class="date-placeholder">To</span>
              <input
                :value="servedListDateTo"
                type="date"
                aria-label="Filter served lists to date"
                :min="servedListDateFrom || undefined"
                @change="emit('update:servedListDateTo', $event.target.value)"
              />
            </div>
            <Button label="Apply" size="small" @click="emit('apply-served-list-date-filter')" />
          </div>
        </div>
      </div>

      <p v-if="historyError" class="history-error" role="alert">{{ historyError }}</p>
      <DataTable :value="visibleServedLists" paginator :rows="10" :rows-per-page-options="[10, 25, 50]" class="dashboard-table served-list-table">
        <Column field="file_name" header="File Name" style="width: 34%" />
        <Column field="imported_at" header="Date Imported" style="width: 23%" />
        <Column field="imported_by" header="Imported By" style="width: 25%" />
        <Column field="rows_imported" header="Rows" style="width: 8%" />
        <Column header="Action" style="width: 10%">
          <template #body="{ data }">
            <button
              v-if="data.id && data.is_own_import"
              :disabled="isUploading"
              type="button"
              class="delete-import"
              :title="`Delete ${data.file_name} and its ${data.rows_imported} records`"
              @click="emit('delete-served-list', data)"
            >
              <i class="pi pi-trash" aria-hidden="true"></i>
              <span class="sr-only">Delete import</span>
            </button>
          </template>
        </Column>
        <template #empty>
          <div class="served-list-empty">{{ historyError ? 'Import history is currently unavailable.' : onlyMyImports ? 'No imports by your account were found.' : 'No served lists have been imported yet.' }}</div>
        </template>
      </DataTable>
    </div>
  </section>
</template>

<script setup>
import AutoComplete from 'primevue/autocomplete';
import ServedListLocations from './ServedListLocations.vue';
import { computed, ref, watch } from 'vue';

const props = defineProps({
  currentTime: { type: String, required: true },
  payoutType: { type: String, default: 'AICS' },
  servedListForm: { type: Object, required: true },
  isUploading: { type: Boolean, default: false },
  servedListMessage: { type: String, default: '' },
  servedListError: { type: Boolean, default: false },
  errorReport: { type: String, default: '' },
  historyError: { type: String, default: '' },
  servedListRows: {
    type: Array,
    default: () => [],
  },
  servedListDateFrom: { type: String, default: '' },
  servedListDateTo: { type: String, default: '' },
  appliedServedListDateLabel: { type: String, default: 'as of today' },
});

const onlyMyImports = ref(false);
const visibleServedLists = computed(() => props.servedListRows.filter(
  (row) => !onlyMyImports.value || row.is_own_import,
));

const canUpload = computed(() => {
  const form = props.servedListForm;
  return !props.isUploading && Boolean(form.file && form.programType && form.province
    && form.municipality && form.barangay && (props.payoutType !== 'ECT' || form.disasterName));
});

const fileInput = ref(null);
const reportUrl = computed(() => `data:text/plain;charset=utf-8,${encodeURIComponent(props.errorReport)}`);
const formatFileSize = (size) => size < 1024 * 1024
  ? `${(size / 1024).toFixed(1)} KB`
  : `${(size / (1024 * 1024)).toFixed(2)} MB`;

function onFileChange(event) {
  emit('select-served-list-file', event);
  event.target.value = '';
}

function removeFile() {
  if (props.isUploading) return;
  props.servedListForm.file = null;
  if (fileInput.value) fileInput.value.value = '';
}

function onDrop(event) {
  if (props.isUploading) return;
  emit('select-served-list-file', { target: { files: event.dataTransfer.files } });
}

watch(() => props.servedListForm.file, (file) => {
  if (!file && fileInput.value) fileInput.value.value = '';
});

const disasterNameOptions = ref([
  'Earthquake',
  'Flood',
  'Typhoon',
  'Landslide',
  'Storm Surge',
  'Volcanic Eruption',
  'Drought',
  'Fire',
  'Heavy Rain',
  'Tropical Storm',
]);
const filteredDisasterNameOptions = ref([...disasterNameOptions.value]);
const isEctImport = computed(() => props.payoutType === 'ECT');

/**
 * What AICS money can be paid under.
 *
 * The import has to be told, because nothing in a served list says which it
 * was, and the dashboard cannot report on AKAP or Uplift separately unless
 * each row carries it. ECT imports have no choice to make.
 */
const programTypeOptions = [
  { label: 'AICS', value: 'AICS' },
  { label: 'AKAP', value: 'AKAP' },
  { label: 'Uplift', value: 'AICS-Uplift' },
];

function setDisasterName(disasterName) {
  props.servedListForm.disasterName = disasterName;
}

function searchDisasterNames({ query }) {
  const searchTerm = query.trim().toLowerCase();

  filteredDisasterNameOptions.value = searchTerm
    ? disasterNameOptions.value.filter((option) => option.toLowerCase().includes(searchTerm))
    : [...disasterNameOptions.value];
}

function addDisasterName() {
  const disasterName = String(props.servedListForm.disasterName || '').trim();

  if (!disasterName) return;

  const existingName = disasterNameOptions.value.find(
    (option) => option.toLowerCase() === disasterName.toLowerCase(),
  );

  if (existingName) {
    props.servedListForm.disasterName = existingName;
    return;
  }

  disasterNameOptions.value.push(disasterName);
  filteredDisasterNameOptions.value = [...disasterNameOptions.value];
  props.servedListForm.disasterName = disasterName;
}

const emit = defineEmits([
  'upload-served-list',
  'delete-served-list',
  'select-served-list-file',
  'update:servedListDateFrom',
  'update:servedListDateTo',
  'apply-served-list-date-filter',
]);
</script>

<style scoped>
.history-scope { display: inline-flex; align-items: center; gap: 8px; color: #55708f; font-size: 0.8rem; }
.history-error { margin: 12px 18px; color: #c62828; }
.import-fields { display: grid; gap: 18px; min-width: 0; margin: 0; padding: 0; border: 0; }
.import-fields:disabled .file-dropzone { opacity: 0.65; cursor: wait; }
.server-list-view {
  display: grid;
  gap: 24px;
}

.server-list-heading {
  position: relative;
  display: flex;
  justify-content: space-between;
  align-items: flex-end;
  gap: 16px;
  min-height: 190px;
  margin-top: 0;
  padding: 38px 40px 30px;
  border-radius: 10px;
  background:
    linear-gradient(90deg, #F3BB2E 0%, #F39D2A 33.33%, #F28E27 66.67%, #DD4B3B 100%) top / 100% 7px no-repeat,
    #2E3192;
  box-shadow: 0 4px 8px rgba(7, 32, 74, 0.38);
}

.eyebrow {
  display: block;
  color: #F3BB2E;
  text-transform: uppercase;
  letter-spacing: 0.08em;
  font-size: 0.72rem;
  font-weight: 800;
}

.server-list-heading h2 {
  margin: 10px 0 0;
  color: #fff;
  font-size: 48px;
  font-weight: 650;
  line-height: 1.05;
}

.server-list-heading > span {
  color: #fff;
  font-size: 0.8rem;
}

.served-list-form {
  display: grid;
  gap: 18px;
  padding: 22px 18px;
  border-radius: 18px;
  background: rgba(255,255,255,0.96);
  border: 1px solid rgba(12, 35, 77, 0.08);
  box-shadow: 0 12px 26px rgba(15, 41, 83, 0.06);
}

.served-field {
  display: grid;
  gap: 8px;
  color: #000000;
  font-size: 0.8rem;
  font-weight: 400;
}

.served-disaster-field :deep(.p-autocomplete),
.served-disaster-field :deep(.p-autocomplete-input),
.served-field :deep(.p-select) {
  width: 100%;
}

.served-field :deep(.p-select-label),
.served-field :deep(.p-autocomplete-input) {
  font-size: 0.75rem;
  font-weight: 400;
}

.file-dropzone {
  position: relative;
  display: grid;
  place-items: center;
  gap: 8px;
  min-height: 120px;
  padding: 18px 16px;
  border: 1.5px dashed #9ab6de;
  border-radius: 12px;
  background: linear-gradient(180deg, #f4f8ff 0%, #edf5ff 100%);
  color: #29548d;
  text-align: center;
  cursor: pointer;
}

.file-dropzone i {
  font-size: 1.5rem;
  color: #2d70c8;
}

.file-dropzone input {
  position: absolute;
  inset: 0;
  opacity: 0;
  cursor: pointer;
}

.file-dropzone .remove-file {
  position: absolute;
  top: 8px;
  right: 8px;
  z-index: 1;
  width: 32px;
  height: 32px;
}

.served-list-message {
  margin: 0;
  color: #1d7b55;
  font-weight: 600;
}

.served-list-message.error {
  color: #c62828;
}

.served-list-actions {
  display: flex;
  justify-content: flex-end;
}

.served-list-actions button {
  width: auto;
  min-width: 120px;
}

.table-panel {
  background: linear-gradient(180deg, rgba(255,255,255,0.96), rgba(245,249,255,0.97));
  border: 1px solid rgba(12, 35, 77, 0.08);
  border-radius: 18px;
  box-shadow: 0 10px 26px rgba(16, 40, 78, 0.08);
  overflow: hidden;
}

.table-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 12px;
  padding: 16px 18px 8px;
  flex-wrap: wrap;
}

.table-header > span {
  color: #15366d;
  font-size: 0.9rem;
  font-weight: 800;
}

.served-list-date-filter {
  display: flex;
  align-items: center;
  gap: 10px;
  color: #55708f;
  font-size: 0.76rem;
  flex-wrap: wrap;
}

.date-range-inputs {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}

.date-range-inputs input {
  border: 1px solid #cbd9eb;
  border-radius: 8px;
  padding: 8px 10px;
  background: #fff;
  color: #0d234a;
}

.date-field {
  position: relative;
  display: inline-flex;
}

.date-placeholder {
  position: absolute;
  top: 50%;
  left: 11px;
  z-index: 1;
  color: #6b7a99;
  font-size: 0.76rem;
  pointer-events: none;
  transform: translateY(-50%);
}

.date-field:not(.empty) .date-placeholder,
.date-field:focus-within .date-placeholder {
  display: none;
}

.date-field.empty input {
  color: transparent;
}

.date-field.empty input:focus {
  color: #0d234a;
}

:deep(.dashboard-table) {
  width: 100%;
}

:deep(.p-datatable-thead > tr > th) {
  background: #f3f7ff;
  color: #1a2d4d;
  font-size: 0.82rem;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.04em;
}

.served-list-empty {
  padding: 18px;
  color: #607897;
}

.delete-import {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 30px;
  height: 30px;
  padding: 0;
  border: 1px solid #e3c7c7;
  border-radius: 6px;
  background: #fff;
  color: #b3261e;
  cursor: pointer;
}

.delete-import:hover {
  background: #b3261e;
  border-color: #b3261e;
  color: #fff;
}

.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}

@media (max-width: 768px) {
  .server-list-heading,
  .table-header {
    flex-direction: column;
    align-items: flex-start;
  }

  .server-list-heading {
    min-height: 170px;
    padding: 30px 22px 24px;
  }

  .server-list-heading h2 { font-size: 40px; }
}
</style>
