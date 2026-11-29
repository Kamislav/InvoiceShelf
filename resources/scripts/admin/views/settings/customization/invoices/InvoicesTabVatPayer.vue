<template>
  <h6 class="text-gray-900 text-lg font-medium">
    {{ $t('settings.customization.invoices.vat_payer') }}
  </h6>
  <p class="mt-1 text-sm text-gray-500">
    {{ $t('settings.customization.invoices.vat_payer_description') }}
  </p>

  <BaseInputGroup required>
    <BaseRadio
      id="invoice_vat_payer_auto"
      v-model="settingsForm.invoice_vat_payer"
      :label="$t('settings.customization.invoices.vat_payer_auto')"
      size="sm"
      name="invoice_vat_payer"
      value="auto"
      class="mt-2"
      @update:modelValue="submitForm"
    />
    <BaseRadio
      id="invoice_vat_payer_yes"
      v-model="settingsForm.invoice_vat_payer"
      :label="$t('settings.customization.invoices.vat_payer_yes')"
      size="sm"
      name="invoice_vat_payer"
      value="YES"
      class="mt-2"
      @update:modelValue="submitForm"
    />
    <BaseRadio
      id="invoice_vat_payer_no"
      v-model="settingsForm.invoice_vat_payer"
      :label="$t('settings.customization.invoices.vat_payer_no')"
      size="sm"
      name="invoice_vat_payer"
      value="NO"
      class="mt-2"
      @update:modelValue="submitForm"
    />
  </BaseInputGroup>
</template>

<script setup>
import { reactive, inject } from 'vue'
import { useCompanyStore } from '@/scripts/admin/stores/company'

const companyStore = useCompanyStore()
const utils = inject('utils')

const settingsForm = reactive({ invoice_vat_payer: 'auto' })

utils.mergeSettings(settingsForm, {
  ...companyStore.selectedCompanySettings,
})

async function submitForm() {
  await companyStore.updateCompanySettings({
    data: {
      settings: {
        ...settingsForm,
      },
    },
    message: 'settings.customization.invoices.invoice_settings_updated',
  })

  return true
}
</script>
