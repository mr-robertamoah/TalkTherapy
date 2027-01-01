<script setup>
// SCRUM-591: an amount field that takes "1,500" as well as "1500" -- the same amount either way. What was typed stays
// as typed; the model gets it without the thousands commas (Support/format.js parseMoneyInput), and the server undoes
// them again before validating (App\Http\Requests\Concerns\NormalizesMoneyInput). A text field (a number field refuses
// commas), with the decimal keypad on phones. Attributes (id, required, disabled, class) go to the input.
import { ref, watch } from 'vue'
import TextInput from '@/Components/TextInput.vue'
import { parseMoneyInput } from '@/Support/format.js'

const model = defineModel({ required: true })

const asText = (value) => (value == null ? '' : String(value))
const text = ref(asText(model.value))

// Set from outside (a form filled in or reset): show it, unless it is what was typed already.
watch(model, (value) => {
    if (asText(parseMoneyInput(text.value)) !== asText(value)) text.value = asText(value)
})
watch(text, (value) => {
    model.value = parseMoneyInput(value)
})

const input = ref(null)
defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
    <TextInput ref="input" v-model="text" type="text" inputmode="decimal" autocomplete="off" />
</template>
