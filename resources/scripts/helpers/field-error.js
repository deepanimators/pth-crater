import { computed, inject } from 'vue'

// BaseInputGroup provides the id of its rendered error element under this key so the
// wrapped control (BaseInput, BaseTextarea, BaseMultiselect) can point aria-describedby at it.
export const FIELD_ERROR_ID = 'fieldErrorId'

export function useFieldError(props) {
  const errorId = inject(FIELD_ERROR_ID, null)

  const ariaInvalid = computed(() =>
    props.invalid || (errorId && errorId.value) ? 'true' : undefined
  )
  const ariaDescribedby = computed(() => (errorId && errorId.value) || undefined)

  return { ariaInvalid, ariaDescribedby }
}
