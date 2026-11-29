/* eslint-disable vue/multi-word-component-names, vue/one-component-per-file -- PrimeVue stubs for this component test */
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

import ProductTabs from './ProductTabs.vue'

vi.mock('@vuetools/useLexicon', () => ({
  useLexicon: () => ({ _: key => key }),
}))

vi.mock('primevue', () => ({
  Tabs: defineComponent({ name: 'Tabs', setup: (_p, { slots }) => () => h('div', slots.default?.()) }),
  TabList: defineComponent({ name: 'TabList', setup: (_p, { slots }) => () => h('div', slots.default?.()) }),
  Tab: defineComponent({
    name: 'Tab',
    setup: (_p, { slots }) => () => h('span', { class: 'tab-title' }, slots.default?.()),
  }),
  TabPanels: defineComponent({ name: 'TabPanels', setup: () => () => null }),
  TabPanel: defineComponent({ name: 'TabPanel', setup: () => () => null }),
  Toast: defineComponent({ name: 'Toast', setup: () => () => null }),
  useToast: () => ({}),
}))

function mountTabs() {
  return mount(ProductTabs, {
    props: {
      productId: 1,
      record: {},
      config: { show_gallery: true, show_categories: false, show_links: false, show_options: false },
    },
    global: {
      stubs: {
        ProductDataFields: true,
        ProductGallery: true,
        ProductCategoriesTab: true,
        ProductLinksTab: true,
        ProductOptionsTab: true,
      },
    },
  })
}

describe('ProductTabs plugin position', () => {
  it('keeps an explicit zero next to the built-in tabs (#946)', async () => {
    const wrapper = mountTabs()

    expect(wrapper.vm.registerPluginTab({ key: 'plugin', title: 'Plugin', position: 0 })).toBe(true)
    await flushPromises()

    expect(wrapper.findAll('.tab-title').map(node => node.text())).toEqual([
      'ms3_tab_product_data',
      'Plugin',
      'ms3_tab_product_gallery',
    ])
  })

  it('uses the default position when the plugin omits it', async () => {
    const wrapper = mountTabs()

    wrapper.vm.registerPluginTab({ key: 'plugin', title: 'Plugin' })
    await flushPromises()

    expect(wrapper.findAll('.tab-title').map(node => node.text())).toEqual([
      'ms3_tab_product_data',
      'ms3_tab_product_gallery',
      'Plugin',
    ])
  })
})
