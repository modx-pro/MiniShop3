/* eslint-disable vue/one-component-per-file -- intentional PrimeVue stubs in tests */
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'

import request from '../../request.js'
import ProductOptionField from './ProductOptionField.vue'

vi.mock('../../request.js', () => ({
  default: {
    get: vi.fn(),
  },
}))

/**
 * Mirrors PrimeVue InputChips commit rules used by comboOptions:
 * Enter, separator (comma), and blur (when addOnBlur) add the typed token.
 */
const InputChipsStub = defineComponent({
  name: 'InputChips',
  props: {
    modelValue: { type: Array, default: () => [] },
    separator: { type: String, default: null },
    addOnBlur: { type: Boolean, default: false },
    inputId: { type: String, default: '' },
    placeholder: { type: String, default: '' },
  },
  emits: ['update:modelValue', 'add', 'remove', 'keyup'],
  setup(props, { emit }) {
    const draft = ref('')

    function commit() {
      const token = draft.value.trim()
      if (!token) {
        return
      }
      const next = [...(props.modelValue || []), token]
      emit('update:modelValue', next)
      emit('add', { value: token })
      draft.value = ''
    }

    return () =>
      h('div', { class: 'input-chips-stub' }, [
        h('input', {
          class: 'chips-draft',
          id: props.inputId,
          value: draft.value,
          placeholder: props.placeholder,
          onInput: event => {
            let next = event.target.value
            if (props.separator && next.includes(props.separator)) {
              draft.value = next.split(props.separator)[0]
              commit()
              event.target.value = draft.value
              return
            }
            draft.value = next
          },
          onKeydown: event => {
            if (event.key === 'Enter') {
              event.preventDefault()
              commit()
            }
          },
          onBlur: () => {
            if (props.addOnBlur) {
              commit()
            }
          },
          onKeyup: event => emit('keyup', event),
        }),
        h('pre', { class: 'chips-model' }, JSON.stringify(props.modelValue)),
      ])
  },
})

function makeSelectStub(name, extraProps = {}) {
  return defineComponent({
    name,
    props: {
      options: { type: Array, default: () => [] },
      optionLabel: { type: String, default: 'label' },
      optionValue: { type: String, default: 'value' },
      inputId: { type: String, default: '' },
      ...extraProps,
    },
    emits: ['update:modelValue', 'change'],
    setup() {
      return () => h('div', { class: 'select-stub' })
    },
  })
}

const MultiSelectStub = makeSelectStub('MultiSelect', {
  modelValue: { type: Array, default: () => [] },
  filter: { type: Boolean, default: false },
})

const SelectStub = makeSelectStub('SelectStub', {
  modelValue: { type: [String, Number, Boolean, Object], default: null },
  showClear: { type: Boolean, default: false },
})

function mountOption(option, stubs = {}) {
  return mount(ProductOptionField, {
    props: { option },
    global: {
      stubs: {
        Checkbox: true,
        DatePicker: true,
        InputNumber: true,
        InputText: true,
        MultiSelect: true,
        Select: true,
        Textarea: true,
        ...stubs,
      },
    },
  })
}

function mountComboOptions(optionOverrides = {}) {
  return mountOption(
    {
      key: 'tags',
      type: 'comboOptions',
      caption: 'Tags',
      value: [],
      required: 0,
      ...optionOverrides,
    },
    { InputChips: InputChipsStub }
  )
}

function hiddenPayload(wrapper, key = 'tags') {
  return wrapper.get(`input[type="hidden"][name="options-${key}"]`).element.value
}

describe('ProductOptionField comboOptions (#702)', () => {
  let wrapper

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
    vi.clearAllMocks()
  })

  it('adds a chip on Enter and writes it to the hidden JSON input', async () => {
    wrapper = mountComboOptions()
    const input = wrapper.get('input.chips-draft')
    await input.setValue('alpha')
    await input.trigger('keydown', { key: 'Enter' })

    expect(JSON.parse(hiddenPayload(wrapper))).toEqual(['alpha'])
    expect(wrapper.emitted('change')?.at(-1)?.[0]).toEqual({ key: 'tags', value: ['alpha'] })
  })

  it('adds a chip when a comma separator is typed', async () => {
    wrapper = mountComboOptions()
    const input = wrapper.get('input.chips-draft')
    await input.setValue('beta,')

    expect(JSON.parse(hiddenPayload(wrapper))).toEqual(['beta'])
    expect(wrapper.emitted('change')?.at(-1)?.[0]).toEqual({ key: 'tags', value: ['beta'] })
  })

  it('adds a chip on blur when add-on-blur is enabled', async () => {
    wrapper = mountComboOptions()
    const input = wrapper.get('input.chips-draft')
    await input.setValue('gamma')
    await input.trigger('blur')

    expect(JSON.parse(hiddenPayload(wrapper))).toEqual(['gamma'])
    expect(wrapper.emitted('change')?.at(-1)?.[0]).toEqual({ key: 'tags', value: ['gamma'] })
  })

  it('loads suggestion pills on first keyup', async () => {
    request.get.mockResolvedValue({ results: ['red', 'green'] })
    wrapper = mountComboOptions()
    const input = wrapper.get('input.chips-draft')
    await input.setValue('r')
    await input.trigger('keyup')
    await flushPromises()

    expect(request.get).toHaveBeenCalledWith('/api/mgr/options/suggestions', {
      key: 'tags',
      limit: 100,
    })
    expect(wrapper.findAll('button.combo-options-suggestion').map(b => b.text())).toEqual([
      'red',
      'green',
    ])
  })
})

describe('ProductOptionField select values (#1126)', () => {
  let wrapper

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
  })

  const multiOption = {
    key: 'opt_m',
    type: 'comboMultiple',
    caption: 'Material',
    required: 0,
  }

  it.each([
    {
      title: 'keeps a saved value that is not in properties.values',
      properties: { values: ['Хлопок', 'Лён'] },
      value: [{ value: 'Сатин' }],
      expected: [
        { label: 'Хлопок', value: 'Хлопок' },
        { label: 'Лён', value: 'Лён' },
        { label: 'Сатин', value: 'Сатин' },
      ],
    },
    {
      title: 'keeps saved values when the option has no values list at all',
      properties: {},
      value: [{ value: 'Сатин' }],
      expected: [{ label: 'Сатин', value: 'Сатин' }],
    },
    {
      title: 'does not duplicate a value that is already in properties.values',
      properties: { values: ['Хлопок', 'Лён'] },
      value: [{ value: 'Хлопок' }],
      expected: [
        { label: 'Хлопок', value: 'Хлопок' },
        { label: 'Лён', value: 'Лён' },
      ],
    },
  ])('$title (comboMultiple)', ({ properties, value, expected }) => {
    wrapper = mountOption({ ...multiOption, properties, value }, { MultiSelect: MultiSelectStub })

    expect(wrapper.findComponent(MultiSelectStub).props('options')).toEqual(expected)
    expect(JSON.parse(hiddenPayload(wrapper, 'opt_m'))).toEqual(value.map(item => item.value))
  })

  it('drops empty saved entries entirely', () => {
    wrapper = mountOption(
      {
        ...multiOption,
        properties: { values: ['Хлопок'] },
        value: [{ value: '' }, { value: 'Сатин' }],
      },
      { MultiSelect: MultiSelectStub }
    )

    expect(wrapper.findComponent(MultiSelectStub).props('options')).toEqual([
      { label: 'Хлопок', value: 'Хлопок' },
      { label: 'Сатин', value: 'Сатин' },
    ])
    expect(JSON.parse(hiddenPayload(wrapper, 'opt_m'))).toEqual(['Сатин'])
  })

  it('keeps a saved value that is not in properties.values (combobox)', () => {
    wrapper = mountOption(
      {
        key: 'size',
        type: 'combobox',
        caption: 'Size',
        required: 0,
        properties: { values: ['S', 'M'] },
        value: 'XL',
      },
      { Select: SelectStub }
    )

    expect(wrapper.findComponent(SelectStub).props('options')).toEqual([
      { label: 'S', value: 'S' },
      { label: 'M', value: 'M' },
      { label: 'XL', value: 'XL' },
    ])
  })

  it('keeps a saved value that is not in properties.values (comboColors)', () => {
    wrapper = mountOption(
      {
        key: 'color',
        type: 'comboColors',
        caption: 'Color',
        required: 0,
        properties: { values: [{ value: 'Red', name: '#ff0000' }] },
        value: [{ value: 'Blue' }],
      },
      { MultiSelect: MultiSelectStub }
    )

    expect(wrapper.findComponent(MultiSelectStub).props('options')).toEqual([
      { label: 'Red', value: 'Red', color: '#ff0000' },
      { label: 'Blue', value: 'Blue' },
    ])
  })
})
