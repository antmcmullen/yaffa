<template>
  <div id="auditorSettingsForm" class="card">
    <form autocomplete="off" @submit.prevent="onSubmit">
      <div class="card-header">
        <div class="card-title">{{ __('Auditor') }}</div>
      </div>

      <div class="card-body">
        <div v-if="loading" class="text-center py-3">
          <i class="fa fa-spinner fa-spin"></i>
          {{ __('Loading settings...') }}
        </div>

        <template v-else>
          <p class="text-muted small">
            {{
              __(
                'The auditor checks your bank statements, artwork proofs and spend against the documents of one Paperless NGX storage path, and writes the matches back to Paperless.',
              )
            }}
          </p>

          <div v-if="!paperlessUrl" class="alert alert-warning">
            {{
              __(
                'No Paperless URL is set on this server (PAPERLESS_URL), so the auditor cannot be used.',
              )
            }}
          </div>

          <!-- General -->
          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="auditor_enabled">
              {{ __('Auditor') }}
            </label>
            <div class="col-sm-8">
              <div class="form-check form-switch mt-2">
                <input
                  id="auditor_enabled"
                  v-model="form.enabled"
                  class="form-check-input"
                  type="checkbox"
                />
                <label class="form-check-label" for="auditor_enabled">
                  {{ __('Show the Auditor page for my account') }}
                </label>
              </div>
            </div>
          </div>

          <div class="row mb-3">
            <div id="auditor_scope_label" class="col-form-label col-sm-4">
              {{ __('What to check') }}
            </div>
            <div
              class="col-sm-8 pt-2"
              role="radiogroup"
              aria-labelledby="auditor_scope_label"
            >
              <div
                v-for="scope in scopes"
                :key="scope.id"
                class="form-check mb-2"
              >
                <input
                  :id="scope.id"
                  v-model="form.statements_only"
                  class="form-check-input"
                  type="radio"
                  name="statements_only"
                  :value="scope.statementsOnly"
                />
                <label class="form-check-label" :for="scope.id">
                  {{ scope.label }}
                  <small class="d-block text-muted">{{ scope.help }}</small>
                </label>
              </div>
            </div>
          </div>

          <!-- Connection -->
          <h6 class="text-muted mt-4 mb-3">{{ __('Paperless connection') }}</h6>
          <div class="row mb-3">
            <label class="col-form-label col-sm-4">{{
              __('Paperless URL')
            }}</label>
            <div class="col-sm-8">
              <div class="form-control-plaintext">
                {{ paperlessUrl || '–' }}
              </div>
              <small class="form-text text-muted">{{
                __('Set on the server.')
              }}</small>
            </div>
          </div>
          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="auditor_token">
              {{ __('API token') }}
            </label>
            <div class="col-sm-8">
              <input
                id="auditor_token"
                v-model="form.paperless_token"
                type="password"
                class="form-control"
                autocomplete="new-password"
                :placeholder="
                  hasToken
                    ? __('A token is stored. Leave empty to keep it.')
                    : __('Paperless API token')
                "
                :class="{ 'is-invalid': errors.paperless_token }"
              />
              <div v-if="errors.paperless_token" class="invalid-feedback">
                {{ errors.paperless_token[0] }}
              </div>
              <div v-if="hasToken" class="form-check mt-1">
                <input
                  id="auditor_clear_token"
                  v-model="form.clear_token"
                  class="form-check-input"
                  type="checkbox"
                />
                <label class="form-check-label small" for="auditor_clear_token">
                  {{ __('Remove the stored token') }}
                </label>
              </div>
              <small class="form-text text-muted d-block">
                {{
                  __(
                    'Use a Paperless user that can see only your storage path. The token is stored encrypted and never shown again.',
                  )
                }}
              </small>
              <button
                type="button"
                class="btn btn-sm btn-outline-primary mt-2"
                :disabled="testing || !paperlessUrl"
                dusk="button-auditor-test"
                @click="testConnection"
              >
                <i
                  class="fa"
                  :class="testing ? 'fa-spinner fa-spin' : 'fa-plug'"
                ></i>
                {{ __('Test connection') }}
              </button>
            </div>
          </div>

          <div v-if="test" class="row mb-3">
            <div class="offset-sm-4 col-sm-8">
              <div v-if="!test.ok" class="alert alert-danger py-2 mb-0">
                {{ test.message }}
              </div>
              <div v-else class="alert alert-success py-2 mb-0">
                {{ __('Connected as :user.', { user: test.username }) }}
                <span v-if="test.storage_path_documents !== null">
                  {{
                    __(':count documents in the storage path.', {
                      count: test.storage_path_documents,
                    })
                  }}
                </span>
                <div
                  v-for="missing in test.missing_permissions"
                  :key="missing"
                  class="text-warning-emphasis small"
                >
                  <i class="fa fa-triangle-exclamation"></i>
                  {{ missingPermissionText(missing) }}
                </div>
                <div
                  v-if="test.inbox_tags && !test.inbox_tags.length"
                  class="small"
                >
                  <i class="fa fa-triangle-exclamation"></i>
                  {{
                    __(
                      'The token cannot see an Inbox tag, so Inbox tags will not be removed.',
                    )
                  }}
                </div>
              </div>
            </div>
          </div>

          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="auditor_storage_path">
              {{ __('Storage path') }}
            </label>
            <div class="col-sm-8">
              <auditor-id-picker
                v-model="form.storage_path_id"
                input-id="auditor_storage_path"
                :options="test?.storage_paths"
              />
              <small class="form-text text-muted">
                {{
                  form.statements_only
                    ? __(
                        'Optional. A statement filed in another storage path gets a warning. Leave empty to accept statements from any storage path.',
                      )
                    : __('All audited documents are in this storage path.')
                }}
              </small>
            </div>
          </div>

          <!-- Statements -->
          <h6 class="text-muted mt-4 mb-3">
            {{ __('Bank statements and checkpoints') }}
          </h6>
          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="auditor_statement_type">
              {{ __('Statement document type') }}
            </label>
            <div class="col-sm-8">
              <auditor-id-picker
                v-model="form.statement_document_type_id"
                input-id="auditor_statement_type"
                :options="test?.document_types"
              />
            </div>
          </div>
          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="auditor_account_field">
              {{ __('Account field') }}
            </label>
            <div class="col-sm-8">
              <auditor-id-picker
                v-model="form.statement_account_field_id"
                input-id="auditor_account_field"
                :options="customFieldOptions"
              />
            </div>
          </div>
          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="auditor_closing_field">
              {{ __('Closing balance field') }}
            </label>
            <div class="col-sm-8">
              <auditor-id-picker
                v-model="form.statement_closing_balance_field_id"
                input-id="auditor_closing_field"
                :options="customFieldOptions"
              />
            </div>
          </div>
          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="auditor_title_prefix">
              {{ __('Statement title prefix') }}
            </label>
            <div class="col-sm-8">
              <input
                id="auditor_title_prefix"
                v-model="form.statement_title_prefix"
                type="text"
                class="form-control"
              />
              <small class="form-text text-muted">
                {{
                  __(
                    'Statement titles are the prefix, then the account number and the date, e.g. statement-12345678-2026-10-01. The account and date are used when the Account field is empty.',
                  )
                }}
              </small>
            </div>
          </div>
          <div class="row mb-3">
            <label class="col-form-label col-sm-4">{{ __('Accounts') }}</label>
            <div class="col-sm-8">
              <div
                v-for="(row, index) in form.statement_accounts"
                :key="index"
                class="d-flex gap-2 mb-2"
              >
                <input
                  v-model="row.label"
                  type="text"
                  class="form-control"
                  :placeholder="__('Paperless account number')"
                  :aria-label="__('Paperless account number')"
                  :list="accountLabelListId"
                />
                <select
                  v-model="row.account_entity_id"
                  class="form-select"
                  :aria-label="__('YAFFA account')"
                >
                  <option :value="null">{{ __('YAFFA account') }}</option>
                  <option
                    v-for="account in accounts"
                    :key="account.id"
                    :value="account.id"
                  >
                    {{ account.name
                    }}{{ account.active ? '' : ' (' + __('inactive') + ')' }}
                  </option>
                </select>
                <button
                  type="button"
                  class="btn btn-outline-danger"
                  :title="__('Remove')"
                  @click="form.statement_accounts.splice(index, 1)"
                >
                  <i class="fa fa-trash"></i>
                </button>
              </div>
              <datalist :id="accountLabelListId">
                <option
                  v-for="label in accountFieldLabels"
                  :key="label"
                  :value="label"
                ></option>
              </datalist>
              <button
                type="button"
                class="btn btn-sm btn-outline-secondary"
                @click="
                  form.statement_accounts.push({
                    label: '',
                    account_entity_id: null,
                  })
                "
              >
                <i class="fa fa-plus"></i>
                {{ __('Add account') }}
              </button>
              <div
                v-if="errorsFor('statement_accounts').length"
                class="text-danger small mt-1"
              >
                {{ errorsFor('statement_accounts')[0] }}
              </div>
              <small class="form-text text-muted d-block">
                {{
                  __(
                    'Each audited bank account: its number in Paperless and its account in YAFFA. Leave empty to skip the statement check.',
                  )
                }}
              </small>
            </div>
          </div>

          <!-- Proofs, spend and income: the values are kept while only statements are checked -->
          <div v-show="!form.statements_only" data-testid="auditor-full-audit">
            <h6 class="text-muted mt-4 mb-3">
              {{ __('Artwork proofs and invoices') }}
            </h6>
            <div
              v-for="picker in proofPickers"
              :key="picker.key"
              class="row mb-3"
            >
              <label
                class="col-form-label col-sm-4"
                :for="'auditor_' + picker.key"
              >
                {{ picker.label }}
              </label>
              <div class="col-sm-8">
                <auditor-id-picker
                  v-model="form[picker.key]"
                  :input-id="'auditor_' + picker.key"
                  :options="picker.options"
                />
              </div>
            </div>
            <div class="row mb-3">
              <label class="col-form-label col-sm-4" for="auditor_split_labels">
                {{ __('Split cost centre labels') }}
              </label>
              <div class="col-sm-8">
                <input
                  id="auditor_split_labels"
                  v-model="splitLabels"
                  type="text"
                  class="form-control"
                />
                <small class="form-text text-muted">
                  {{
                    __(
                      'Comma-separated. An invoice with one of these labels covers several cost centres, so it matches a proof for any cost centre.',
                    )
                  }}
                </small>
              </div>
            </div>

            <!-- Spend -->
            <h6 class="text-muted mt-4 mb-3">
              {{ __('Spend and supporting documents') }}
            </h6>
            <div class="row mb-3">
              <label class="col-form-label col-sm-4" for="auditor_late_claim">
                {{ __('Late Claim Date field') }}
              </label>
              <div class="col-sm-8">
                <auditor-id-picker
                  v-model="form.late_claim_date_field_id"
                  input-id="auditor_late_claim"
                  :options="customFieldOptions"
                />
                <small class="form-text text-muted">
                  {{
                    __(
                      'A date field for when a cost was claimed and repaid, if later than the invoice date.',
                    )
                  }}
                </small>
              </div>
            </div>
            <div class="row mb-3">
              <label class="col-form-label col-sm-4" for="auditor_ids_field">
                {{ __('YAFFA ids field') }}
              </label>
              <div class="col-sm-8">
                <input
                  id="auditor_ids_field"
                  v-model="form.yaffa_ids_field_name"
                  type="text"
                  class="form-control"
                  :list="textFieldListId"
                />
                <datalist :id="textFieldListId">
                  <option
                    v-for="field in textFields"
                    :key="field.id"
                    :value="field.name"
                  ></option>
                </datalist>
                <small class="form-text text-muted">
                  {{
                    __(
                      'Name of the Paperless text field the sync writes the YAFFA transaction ids to. It must exist in Paperless.',
                    )
                  }}
                </small>
              </div>
            </div>

            <!-- Exemptions -->
            <h6 class="text-muted mt-4 mb-3">{{ __('No document needed') }}</h6>
            <p class="text-muted small">
              {{
                __(
                  'Spend or income from these payees, or in these categories (including their subcategories), needs no document. The auditor lists them separately with a total per rule, so the exempt balance can still be checked.',
                )
              }}
            </p>
            <div
              v-for="(rule, index) in form.exemptions"
              :key="index"
              class="row g-2 mb-2 align-items-start"
              :data-exemption-row="index"
            >
              <div class="col-md-2">
                <select
                  v-model="rule.applies_to"
                  class="form-select"
                  :aria-label="__('Applies to')"
                >
                  <option value="both">{{ __('Spend and income') }}</option>
                  <option value="spend">{{ __('Spend') }}</option>
                  <option value="income">{{ __('Income') }}</option>
                </select>
              </div>
              <div class="col-md-2">
                <select
                  v-model="rule.match"
                  class="form-select"
                  :aria-label="__('Match by')"
                  @change="rule.id = null"
                >
                  <option value="payee">{{ __('Payee') }}</option>
                  <option value="category">{{ __('Category') }}</option>
                </select>
              </div>
              <div class="col-md-4">
                <select
                  v-model="rule.id"
                  class="form-select"
                  :aria-label="
                    rule.match === 'payee' ? __('Payee') : __('Category')
                  "
                  :class="{
                    'is-invalid': errors['exemptions.' + index + '.id'],
                  }"
                >
                  <option :value="null">
                    {{ rule.match === 'payee' ? __('Payee') : __('Category') }}
                  </option>
                  <option
                    v-for="option in rule.match === 'payee'
                      ? payees
                      : categories"
                    :key="option.id"
                    :value="option.id"
                  >
                    {{ option.name
                    }}{{ option.active ? '' : ' (' + __('inactive') + ')' }}
                  </option>
                </select>
                <div
                  v-if="errors['exemptions.' + index + '.id']"
                  class="invalid-feedback"
                >
                  {{ errors['exemptions.' + index + '.id'][0] }}
                </div>
              </div>
              <div class="col-md-3">
                <input
                  v-model="rule.note"
                  type="text"
                  class="form-control"
                  maxlength="191"
                  :placeholder="__('Reason')"
                  :aria-label="__('Reason')"
                />
              </div>
              <div class="col-md-1">
                <button
                  type="button"
                  class="btn btn-outline-danger"
                  :title="__('Remove')"
                  @click="form.exemptions.splice(index, 1)"
                >
                  <i class="fa fa-trash"></i>
                </button>
              </div>
            </div>
            <button
              type="button"
              class="btn btn-sm btn-outline-secondary"
              dusk="button-auditor-add-exemption"
              @click="
                form.exemptions.push({
                  applies_to: 'income',
                  match: 'payee',
                  id: null,
                  note: '',
                })
              "
            >
              <i class="fa fa-plus"></i>
              {{ __('Add rule') }}
            </button>
          </div>
        </template>
      </div>

      <div v-if="!loading" class="card-footer">
        <button
          type="submit"
          class="btn btn-primary"
          :disabled="saving"
          dusk="button-auditor-save"
        >
          <i v-if="saving" class="fa fa-spinner fa-spin"></i>
          {{ __('Save') }}
        </button>
        <a
          v-if="savedEnabled"
          :href="route('reports.auditor')"
          class="btn btn-link"
        >
          {{ __('Open the auditor') }}
        </a>
      </div>
    </form>
  </div>
</template>

<script>
  import { __ } from '@/shared/lib/i18n';
  import * as toastHelpers from '@/shared/lib/toast';
  import AuditorIdPicker from './AuditorIdPicker.vue';

  const emptyForm = () => ({
    enabled: false,
    statements_only: false,
    paperless_token: '',
    clear_token: false,
    storage_path_id: null,
    statement_document_type_id: null,
    statement_account_field_id: null,
    statement_closing_balance_field_id: null,
    statement_title_prefix: '',
    statement_accounts: [],
    proof_document_type_id: null,
    invoice_document_type_id: null,
    order_field_id: null,
    cost_centre_field_id: null,
    split_cost_centre_labels: [],
    late_claim_date_field_id: null,
    yaffa_ids_field_name: '',
    exemptions: [],
  });

  export default {
    name: 'AuditorSettings',
    components: { AuditorIdPicker },
    data: () => ({
      form: emptyForm(),
      accounts: [],
      payees: [],
      categories: [],
      paperlessUrl: null,
      hasToken: false,
      savedEnabled: false,
      loading: true,
      saving: false,
      testing: false,
      test: null,
      errors: {},
      accountLabelListId: 'auditor-account-labels',
      textFieldListId: 'auditor-text-fields',
    }),
    computed: {
      splitLabels: {
        get() {
          return this.form.split_cost_centre_labels.join(', ');
        },
        set(value) {
          this.form.split_cost_centre_labels = value
            .split(',')
            .map((label) => label.trim())
            .filter((label) => label !== '');
        },
      },
      scopes() {
        return [
          {
            id: 'auditor_scope_full',
            statementsOnly: false,
            label: __('Full audit'),
            help: __(
              'Bank statements, artwork proofs, spend and income. Every withdrawal and deposit needs a supporting document.',
            ),
          },
          {
            id: 'auditor_scope_statements',
            statementsOnly: true,
            label: __('Bank statements only'),
            help: __(
              'Each account needs a bank statement and a matching balance checkpoint every month. Spend and income are not checked.',
            ),
          },
        ];
      },
      customFieldOptions() {
        return this.test?.custom_fields ?? null;
      },
      textFields() {
        return (this.test?.custom_fields ?? []).filter((field) =>
          ['string', 'longtext'].includes(field.data_type),
        );
      },
      accountFieldLabels() {
        const field = (this.test?.custom_fields ?? []).find(
          (candidate) => candidate.id === this.form.statement_account_field_id,
        );
        return field ? [...new Set(field.options)] : [];
      },
      proofPickers() {
        return [
          {
            key: 'proof_document_type_id',
            label: __('Proof document type'),
            options: this.test?.document_types,
          },
          {
            key: 'invoice_document_type_id',
            label: __('Invoice document type'),
            options: this.test?.document_types,
          },
          {
            key: 'order_field_id',
            label: __('Order number field'),
            options: this.customFieldOptions,
          },
          {
            key: 'cost_centre_field_id',
            label: __('Cost centre field'),
            options: this.customFieldOptions,
          },
        ];
      },
    },
    created() {
      this.load();
    },
    methods: {
      __,
      apply(data) {
        this.paperlessUrl = data.paperless_url;
        this.accounts = data.accounts ?? [];
        this.payees = data.payees ?? [];
        this.categories = data.categories ?? [];
        this.hasToken = data.settings.has_token;
        this.savedEnabled = data.settings.enabled;
        this.form = {
          ...emptyForm(),
          ...data.settings,
          statement_accounts: (data.settings.statement_accounts ?? []).map(
            (row) => ({ ...row }),
          ),
          exemptions: (data.settings.exemptions ?? []).map((rule) => ({
            ...rule,
            note: rule.note ?? '',
          })),
          paperless_token: '',
          clear_token: false,
        };
        delete this.form.has_token;
      },
      load() {
        axios
          .get(this.route('api.v1.auditor.settings.show'))
          .then((response) => this.apply(response.data))
          .catch(() =>
            toastHelpers.showErrorToast(
              __('Failed to load the auditor settings.'),
            ),
          )
          .finally(() => {
            this.loading = false;
          });
      },
      errorsFor(prefix) {
        return Object.entries(this.errors)
          .filter(([key]) => key === prefix || key.startsWith(prefix + '.'))
          .flatMap(([, messages]) => messages);
      },
      missingPermissionText(missing) {
        return (
          {
            documents: __('The token cannot view documents.'),
            custom_fields: __(
              'The token cannot view custom fields, so their names and the Account field labels are not available.',
            ),
            tags: __('The token cannot view tags.'),
            write_back: __(
              'The token cannot change documents, so the sync to Paperless will fail.',
            ),
          }[missing] ?? missing
        );
      },
      testConnection() {
        this.testing = true;
        axios
          .post(this.route('api.v1.auditor.settings.test'), {
            paperless_token: this.form.paperless_token || null,
            storage_path_id: this.form.storage_path_id,
          })
          .then((response) => {
            this.test = response.data;
          })
          .catch(() => {
            this.test = {
              ok: false,
              message: __('An error occurred. Please try again later.'),
            };
          })
          .finally(() => {
            this.testing = false;
          });
      },
      onSubmit() {
        this.saving = true;
        this.errors = {};
        const payload = {
          ...this.form,
          paperless_token: this.form.paperless_token || null,
          statement_title_prefix: this.form.statement_title_prefix || null,
          yaffa_ids_field_name: this.form.yaffa_ids_field_name || null,
          statement_accounts: this.form.statement_accounts.filter(
            (row) => row.label !== '' || row.account_entity_id !== null,
          ),
          exemptions: this.form.exemptions
            // An unfinished rule is hidden in a statements-only audit, so its error could not be seen
            .filter((rule) => !this.form.statements_only || rule.id !== null)
            .map((rule) => ({
              ...rule,
              note: rule.note || null,
            })),
        };

        axios
          .put(this.route('api.v1.auditor.settings.update'), payload)
          .then((response) => {
            this.apply(response.data);
            toastHelpers.showSuccessToast(__('Auditor settings saved'));
          })
          .catch((error) => {
            if (error.response?.status === 422) {
              this.errors = error.response.data.errors ?? {};
              toastHelpers.showErrorToast(
                __('Validation failed. Please check the form for errors.'),
              );
            } else {
              toastHelpers.showErrorToast(
                __('An error occurred. Please try again later.'),
              );
            }
          })
          .finally(() => {
            this.saving = false;
          });
      },
    },
  };
</script>
