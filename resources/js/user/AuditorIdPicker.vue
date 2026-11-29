<template>
  <select
    v-if="hasOptions"
    :id="inputId"
    class="form-select"
    :value="modelValue ?? ''"
    @change="onSelect($event.target.value)"
  >
    <option value="">{{ __('Not used') }}</option>
    <option v-for="option in options" :key="option.id" :value="option.id">
      {{ option.name }} (#{{ option.id }})
    </option>
    <option v-if="modelValue && !selectedIsListed" :value="modelValue">
      #{{ modelValue }} – {{ __('not visible to this token') }}
    </option>
  </select>
  <input
    v-else
    :id="inputId"
    type="number"
    min="1"
    class="form-control"
    :placeholder="__('Paperless ID')"
    :value="modelValue ?? ''"
    @input="onSelect($event.target.value)"
  />
</template>

<script>
  import { __ } from '@/shared/lib/i18n';

  /**
   * A Paperless id: a dropdown of the objects the token can see, or a plain number box when the
   * token cannot list them.
   */
  export default {
    name: 'AuditorIdPicker',
    props: {
      modelValue: {
        type: [Number, null],
        default: null,
      },
      options: {
        type: [Array, null],
        default: null,
      },
      inputId: {
        type: String,
        required: true,
      },
    },
    emits: ['update:modelValue'],
    computed: {
      hasOptions() {
        return Array.isArray(this.options) && this.options.length > 0;
      },
      selectedIsListed() {
        return this.options.some((option) => option.id === this.modelValue);
      },
    },
    methods: {
      __,
      onSelect(value) {
        const id = parseInt(value, 10);
        this.$emit('update:modelValue', Number.isNaN(id) ? null : id);
      },
    },
  };
</script>
