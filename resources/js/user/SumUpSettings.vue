<template>
  <div id="sumUpSettingsForm" class="card">
    <form autocomplete="off" @submit.prevent="onSubmit">
      <div class="card-header">
        <div class="card-title">{{ __('SumUp import') }}</div>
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
                'Every morning, the card sales, refunds and fees of the days before are copied from your SumUp account into one YAFFA account. Payouts to your bank are not copied: record them from the bank side as a transfer from that account. Cash sales recorded in the SumUp app are skipped.',
              )
            }}
          </p>

          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="sumup_enabled">
              {{ __('SumUp import') }}
            </label>
            <div class="col-sm-8">
              <div class="form-check form-switch mt-2">
                <input
                  id="sumup_enabled"
                  v-model="form.enabled"
                  class="form-check-input"
                  type="checkbox"
                  :class="{ 'is-invalid': errors.enabled }"
                />
                <label class="form-check-label" for="sumup_enabled">
                  {{ __('Import from SumUp every day') }}
                </label>
                <div v-if="errors.enabled" class="invalid-feedback">
                  {{ errors.enabled[0] }}
                </div>
              </div>
            </div>
          </div>

          <!-- Connection -->
          <h6 class="text-muted mt-4 mb-3">{{ __('SumUp connection') }}</h6>
          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="sumup_merchant_code">
              {{ __('Merchant code') }}
            </label>
            <div class="col-sm-8">
              <input
                id="sumup_merchant_code"
                v-model="form.merchant_code"
                type="text"
                class="form-control"
                maxlength="32"
                :class="{ 'is-invalid': errors.merchant_code }"
              />
              <div v-if="errors.merchant_code" class="invalid-feedback">
                {{ errors.merchant_code[0] }}
              </div>
            </div>
          </div>
          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="sumup_api_key">
              {{ __('API key') }}
            </label>
            <div class="col-sm-8">
              <input
                id="sumup_api_key"
                v-model="form.api_key"
                type="password"
                class="form-control"
                autocomplete="new-password"
                :placeholder="
                  hasApiKey
                    ? __('A key is stored. Leave empty to keep it.')
                    : __('SumUp secret API key')
                "
                :class="{ 'is-invalid': errors.api_key }"
              />
              <div v-if="errors.api_key" class="invalid-feedback">
                {{ errors.api_key[0] }}
              </div>
              <small class="form-text text-muted">
                {{
                  __(
                    'Create one on me.sumup.com under Settings, For Developers, Toolkit, API Keys. It is stored encrypted and never shown again.',
                  )
                }}
              </small>
              <div v-if="hasApiKey" class="form-check mt-1">
                <input
                  id="sumup_clear_api_key"
                  v-model="form.clear_api_key"
                  class="form-check-input"
                  type="checkbox"
                />
                <label class="form-check-label" for="sumup_clear_api_key">
                  {{ __('Remove the stored key') }}
                </label>
              </div>
            </div>
          </div>
          <div class="row mb-3">
            <div class="col-sm-8 offset-sm-4">
              <button
                type="button"
                class="btn btn-outline-secondary btn-sm"
                :disabled="testing"
                @click="testConnection"
              >
                <i v-if="testing" class="fa fa-spinner fa-spin me-1"></i>
                {{ __('Test connection') }}
              </button>
              <div
                v-if="test"
                class="mt-2 small"
                :class="test.ok ? 'text-success' : 'text-danger'"
              >
                {{ test.message }}
              </div>
            </div>
          </div>

          <!-- Where it goes -->
          <h6 class="text-muted mt-4 mb-3">{{ __('Recording in YAFFA') }}</h6>
          <div v-for="picker in pickers" :key="picker.key" class="row mb-3">
            <label class="col-form-label col-sm-4" :for="'sumup_' + picker.key">
              {{ picker.label }}
            </label>
            <div class="col-sm-8">
              <select
                :id="'sumup_' + picker.key"
                v-model="form[picker.key]"
                class="form-select"
                :class="{ 'is-invalid': errors[picker.key] }"
              >
                <option :value="null">–</option>
                <option
                  v-for="option in picker.options"
                  :key="option.id"
                  :value="option.id"
                >
                  {{ option.name
                  }}{{ option.active ? '' : ' (' + __('inactive') + ')' }}
                </option>
              </select>
              <div v-if="errors[picker.key]" class="invalid-feedback">
                {{ errors[picker.key][0] }}
              </div>
              <small v-if="picker.help" class="form-text text-muted">{{
                picker.help
              }}</small>
            </div>
          </div>
          <div class="row mb-3">
            <label class="col-form-label col-sm-4" for="sumup_import_from">
              {{ __('Import from') }}
            </label>
            <div class="col-sm-8">
              <input
                id="sumup_import_from"
                v-model="form.import_from"
                type="date"
                class="form-control"
                :class="{ 'is-invalid': errors.import_from }"
              />
              <div v-if="errors.import_from" class="invalid-feedback">
                {{ errors.import_from[0] }}
              </div>
              <small class="form-text text-muted">
                {{
                  __(
                    'The first day to copy. Pick the day after the last sale you entered by hand, so nothing is recorded twice. Days follow :timezone time.',
                    { timezone },
                  )
                }}
              </small>
            </div>
          </div>

          <!-- Category rules -->
          <h6 class="text-muted mt-4 mb-3">{{ __('Categories for sales') }}</h6>
          <p class="text-muted small">
            {{
              __(
                'Each sale is split by the item names in SumUp. The first rule whose text appears in an item name or the sale description decides the category; anything else goes to the default category.',
              )
            }}
          </p>
          <div
            v-for="(rule, index) in form.category_rules"
            :key="index"
            class="row g-2 mb-2"
          >
            <div class="col-sm-4">
              <input
                v-model="rule.match"
                type="text"
                class="form-control"
                maxlength="64"
                :placeholder="__('Text in the item name')"
                :aria-label="__('Text in the item name')"
                :class="{
                  'is-invalid': errors['category_rules.' + index + '.match'],
                }"
              />
            </div>
            <div class="col-sm-7">
              <select
                v-model="rule.category_id"
                class="form-select"
                :aria-label="__('Category')"
                :class="{
                  'is-invalid':
                    errors['category_rules.' + index + '.category_id'],
                }"
              >
                <option :value="null">{{ __('Category') }}</option>
                <option
                  v-for="category in categories"
                  :key="category.id"
                  :value="category.id"
                >
                  {{ category.name
                  }}{{ category.active ? '' : ' (' + __('inactive') + ')' }}
                </option>
              </select>
            </div>
            <div class="col-sm-1">
              <button
                type="button"
                class="btn btn-outline-danger"
                :title="__('Remove')"
                :aria-label="__('Remove')"
                @click="form.category_rules.splice(index, 1)"
              >
                <i class="fa fa-trash"></i>
              </button>
            </div>
          </div>
          <div
            v-if="errorsFor('category_rules').length"
            class="text-danger small mb-2"
          >
            {{ errorsFor('category_rules')[0] }}
          </div>
          <button
            type="button"
            class="btn btn-outline-secondary btn-sm"
            @click="form.category_rules.push({ match: '', category_id: null })"
          >
            <i class="fa fa-plus me-1"></i>
            {{ __('Add rule') }}
          </button>

          <!-- Last run -->
          <h6 class="text-muted mt-4 mb-3">{{ __('Last import') }}</h6>
          <div v-if="!lastRun.at" class="text-muted small">
            {{ __('Not run yet.') }}
          </div>
          <div v-else class="small">
            <div>{{ formatDateTime(lastRun.at) }}</div>
            <div v-if="lastRun.error" class="text-danger">
              {{ lastRun.error }}
            </div>
            <div v-else-if="lastRun.summary">
              {{ lastRunText }}
              <span v-if="lastRun.summary.uncategorised">
                {{
                  __(':count went to the default category.', {
                    count: lastRun.summary.uncategorised,
                  })
                }}
              </span>
              <span v-if="lastRun.summary.waiting">
                {{
                  __(':count are waiting for SumUp and will follow.', {
                    count: lastRun.summary.waiting,
                  })
                }}
              </span>
            </div>
          </div>
        </template>
      </div>

      <div v-if="!loading" class="card-footer d-flex gap-2">
        <button type="submit" class="btn btn-primary" :disabled="saving">
          <i v-if="saving" class="fa fa-spinner fa-spin me-1"></i>
          {{ __('Save') }}
        </button>
        <button
          type="button"
          class="btn btn-outline-primary"
          :disabled="!savedEnabled || importing"
          :title="savedEnabled ? '' : __('Turn the import on and save first.')"
          @click="importNow"
        >
          <i v-if="importing" class="fa fa-spinner fa-spin me-1"></i>
          {{ __('Import now') }}
        </button>
      </div>
    </form>
  </div>
</template>

<script>
  import { __ } from '@/shared/lib/i18n';
  import * as toastHelpers from '@/shared/lib/toast';

  const emptyForm = () => ({
    enabled: false,
    merchant_code: '',
    api_key: '',
    clear_api_key: false,
    account_entity_id: null,
    sale_payee_id: null,
    fee_payee_id: null,
    default_category_id: null,
    fee_category_id: null,
    import_from: '',
    category_rules: [],
  });

  export default {
    name: 'SumUpSettings',
    data: () => ({
      form: emptyForm(),
      accounts: [],
      payees: [],
      categories: [],
      timezone: '',
      hasApiKey: false,
      savedEnabled: false,
      lastRun: { at: null, summary: null, error: null },
      loading: true,
      saving: false,
      testing: false,
      importing: false,
      test: null,
      errors: {},
    }),
    computed: {
      lastRunText() {
        const summary = this.lastRun.summary;
        // The totals go first: __() replaces in order, and ":sales" is the start of ":sales_total"
        return __(
          ':from to :until: :sales sales (:sales_total), :refunds refunds (:refunds_total), :fees fee entries (:fees_total).',
          {
            sales_total: summary.sales_total,
            refunds_total: summary.refunds_total,
            fees_total: summary.fees_total,
            from: summary.from,
            until: summary.until,
            sales: summary.sales,
            refunds: summary.refunds,
            fees: summary.fees,
          },
        );
      },
      pickers() {
        return [
          {
            key: 'account_entity_id',
            label: __('SumUp account in YAFFA'),
            options: this.accounts,
            help: __('Sales go into this account, fees come out of it.'),
          },
          {
            key: 'sale_payee_id',
            label: __('Sales come from'),
            options: this.payees,
          },
          {
            key: 'default_category_id',
            label: __('Default sales category'),
            options: this.categories,
            help: __('For sales no rule below matches.'),
          },
          {
            key: 'fee_payee_id',
            label: __('Fees are paid to'),
            options: this.payees,
          },
          {
            key: 'fee_category_id',
            label: __('Fee category'),
            options: this.categories,
            help: __('SumUp fees are recorded as one entry per day.'),
          },
        ];
      },
    },
    created() {
      this.load();
    },
    methods: {
      __,
      formatDateTime(value) {
        return new Date(value).toLocaleString();
      },
      apply(data) {
        this.accounts = data.accounts ?? [];
        this.payees = data.payees ?? [];
        this.categories = data.categories ?? [];
        this.timezone = data.timezone;
        this.hasApiKey = data.settings.has_api_key;
        this.savedEnabled = data.settings.enabled;
        this.lastRun = data.last_run ?? {
          at: null,
          summary: null,
          error: null,
        };
        this.form = {
          ...emptyForm(),
          ...data.settings,
          merchant_code: data.settings.merchant_code ?? '',
          import_from: data.settings.import_from ?? '',
          category_rules: (data.settings.category_rules ?? []).map((rule) => ({
            ...rule,
          })),
          api_key: '',
          clear_api_key: false,
        };
        delete this.form.has_api_key;
      },
      load() {
        axios
          .get(this.route('api.v1.sumup.settings.show'))
          .then((response) => this.apply(response.data))
          .catch(() =>
            toastHelpers.showErrorToast(
              __('Failed to load the SumUp settings.'),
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
      testConnection() {
        this.testing = true;
        axios
          .post(this.route('api.v1.sumup.settings.test'), {
            api_key: this.form.api_key || null,
            merchant_code: this.form.merchant_code || null,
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
      importNow() {
        this.importing = true;
        axios
          .post(this.route('api.v1.sumup.import'))
          .then((response) => {
            toastHelpers.showSuccessToast(response.data.message);
          })
          .catch((error) => {
            toastHelpers.showErrorToast(
              error.response?.data?.message ??
                __('An error occurred. Please try again later.'),
            );
          })
          .finally(() => {
            this.importing = false;
          });
      },
      onSubmit() {
        this.saving = true;
        this.errors = {};
        const payload = {
          ...this.form,
          api_key: this.form.api_key || null,
          merchant_code: this.form.merchant_code || null,
          import_from: this.form.import_from || null,
          category_rules: this.form.category_rules.filter(
            (rule) => rule.match !== '' || rule.category_id !== null,
          ),
        };

        axios
          .put(this.route('api.v1.sumup.settings.update'), payload)
          .then((response) => {
            this.apply(response.data);
            toastHelpers.showSuccessToast(__('SumUp settings saved'));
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
