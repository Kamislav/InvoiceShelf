<script setup lang="ts">
import { reactive } from 'vue'
import { useCompanyStore } from '@/scripts/stores/company.store'

const companyStore = useCompanyStore()

const settingsForm = reactive<{ invoice_vat_payer: string }>({
  invoice_vat_payer:
    companyStore.selectedCompanySettings.invoice_vat_payer ?? 'auto',
})

const vatPayerOptions = [
  { key: 'settings.customization.invoices.vat_payer_auto', value: 'auto' },
  { key: 'settings.customization.invoices.vat_payer_yes', value: 'YES' },
  { key: 'settings.customization.invoices.vat_payer_no', value: 'NO' },
]

async function submitForm(): Promise<void> {
  await companyStore.updateCompanySettings({
    data: {
      settings: {
        ...settingsForm,
      },
    },
    message: 'settings.customization.invoices.invoice_settings_updated',
  })
}
</script>

<template>
  <BaseSettingCard
    :title="$t('settings.customization.invoices.vat_payer')"
    :description="$t('settings.customization.invoices.vat_payer_description')"
  >
    <fieldset class="flex flex-col mt-1.5">
      <legend class="sr-only">{{ $t('settings.customization.invoices.vat_payer') }}</legend>
      <BaseRadio
        v-for="option in vatPayerOptions"
        :id="`invoice_vat_payer_${option.value}`"
        :key="option.value"
        v-model="settingsForm.invoice_vat_payer"
        :label="$t(option.key)"
        size="sm"
        name="invoice_vat_payer"
        :value="option.value"
        class="mt-2"
        @update:model-value="submitForm"
      />
    </fieldset>
  </BaseSettingCard>
</template>
