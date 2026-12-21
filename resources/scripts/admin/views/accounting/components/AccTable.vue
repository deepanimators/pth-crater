<template>
  <div class="overflow-hidden bg-white border border-gray-200 rounded-lg shadow">
    <table class="block min-w-full divide-y divide-gray-200 md:table">
      <thead class="hidden bg-gray-50 md:table-header-group">
        <tr>
          <th
            v-for="col in columns"
            :key="col.key"
            class="
              px-4
              py-3
              text-xs
              font-medium
              tracking-wider
              text-gray-500
              uppercase
              whitespace-nowrap
            "
            :class="col.align === 'right' ? 'text-right' : 'text-left'"
          >
            {{ col.label }}
          </th>
        </tr>
      </thead>

      <tbody class="block divide-y divide-gray-200 md:table-row-group">
        <tr v-if="loading" class="block md:table-row">
          <td
            :colspan="columns.length"
            class="block px-4 py-8 text-sm text-center text-gray-500 md:table-cell"
          >
            <BaseSpinner class="inline w-5 h-5 text-primary-500" />
          </td>
        </tr>

        <tr v-else-if="!rows.length" class="block md:table-row">
          <td
            :colspan="columns.length"
            class="block px-4 py-8 text-sm text-center text-gray-500 md:table-cell"
          >
            {{ emptyText || $t('accounting.no_results') }}
          </td>
        </tr>

        <template v-else>
          <tr
            v-for="(row, index) in rows"
            :key="row[rowKey] !== undefined ? row[rowKey] : index"
            class="block px-4 py-3 hover:bg-gray-50 md:table-row md:p-0"
            :class="rowClass ? rowClass(row) : ''"
          >
            <td
              v-for="col in columns"
              :key="col.key"
              class="
                flex
                items-center
                justify-between
                py-1
                text-sm text-gray-700
                md:table-cell md:px-4 md:py-3
              "
              :class="[
                col.align === 'right' ? 'md:text-right' : 'md:text-left',
                col.tdClass || '',
              ]"
            >
              <span
                v-if="col.label"
                class="mr-3 text-xs font-medium text-gray-500 uppercase md:hidden"
              >
                {{ col.label }}
              </span>
              <span class="min-w-0 text-right md:text-inherit" :class="col.align === 'right' ? '' : 'md:text-left'">
                <slot :name="`cell-${col.key}`" :row="row">
                  {{ row[col.key] }}
                </slot>
              </span>
            </td>
          </tr>
        </template>
      </tbody>
    </table>
  </div>
</template>

<script setup>
defineProps({
  columns: {
    type: Array,
    required: true,
  },
  rows: {
    type: Array,
    default: () => [],
  },
  rowKey: {
    type: String,
    default: 'id',
  },
  loading: {
    type: Boolean,
    default: false,
  },
  emptyText: {
    type: String,
    default: '',
  },
  rowClass: {
    type: Function,
    default: null,
  },
})
</script>
