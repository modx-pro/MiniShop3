/**
 * UI handlers for order
 *
 * Manages order forms: auto-save fields, validation, submission.
 */
class OrderUI {
  /**
   * @param {OrderAPI} orderAPI - Order API instance
   * @param {Object} hooks - Hook system
   * @param {Object} message - Message system
   * @param {Object} config - Configuration
   */
  constructor (orderAPI, hooks, message, config) {
    this.order = orderAPI
    this.hooks = hooks
    this.message = message
    this.config = config
  }

  get selectors () {
    return this.config?.selectors || {}
  }

  /**
   * Initialize UI handlers
   */
  init () {
    document.querySelectorAll(this.selectors.formOrder).forEach(form => {
      this.initForm(form)
    })

    // Listen for cart updates to recalculate delivery cost
    // (e.g., free delivery threshold may be reached)
    document.addEventListener('ms3:cart:updated', () => {
      this.updateOrderCosts()
    })
  }

  /**
   * Initialize single form
   *
   * @param {HTMLFormElement} form - Order form
   */
  initForm (form) {
    const inputs = form.querySelectorAll('input, textarea, select')

    inputs.forEach(input => {
      if (input.name === 'address_hash') {
        this.initAddressInput(input)
      } else {
        this.initRegularInput(input)
      }
    })

    this.preselectDefaults(form).catch(error => {
      console.error('[OrderUI] Preselect failed:', error)
    })
  }

  /**
   * Preselect delivery/payment for a fresh draft.
   *
   * Server renders no radio as checked while draft has delivery_id/payment_id = 0,
   * so the order costs stay zero until the user clicks something. The choice is
   * written by one order/set request and applied to the UI only on success.
   *
   * @param {HTMLFormElement} form - Order form
   */
  async preselectDefaults (form) {
    const deliveryInputs = [...form.querySelectorAll('input[name="delivery_id"]')]
    if (!deliveryInputs.length) return

    const selectedDelivery = this.checkedInput(form, 'delivery_id')
    const delivery = selectedDelivery || deliveryInputs[0]
    this.syncPaymentVisibility(form, delivery)

    const fields = {}
    if (!selectedDelivery) {
      fields.delivery_id = delivery.value
    }

    let payment = this.checkedInput(form, 'payment_id')
    if (!payment) {
      payment = this.firstAllowedPayment(form)
      if (payment) fields.payment_id = payment.value
    }

    if (!Object.keys(fields).length) return
    if (!await this.saveDraftFields(fields)) return

    // Пока шёл запрос, пользователь мог выбрать другое - не перетираем.
    if (fields.delivery_id !== undefined && !this.checkedInput(form, 'delivery_id')) {
      delivery.checked = true
    }
    if (fields.payment_id !== undefined && payment && !this.checkedInput(form, 'payment_id')) {
      payment.checked = true
    }

    await this.updateOrderCosts()
  }

  /**
   * Show only payments linked to the delivery and clear an incompatible choice.
   *
   * The server requires an explicit msDeliveryMember link, so a delivery
   * without payments leaves no payment available.
   *
   * @param {HTMLFormElement} form - Order form
   * @param {HTMLInputElement|null} deliveryInput - Selected delivery
   */
  syncPaymentVisibility (form, deliveryInput) {
    const allowed = this.allowedPaymentIds(deliveryInput)

    form.querySelectorAll('input[name="payment_id"]').forEach(input => {
      const option = input.closest('.payment-option') || input.parentElement
      const isAllowed = allowed.includes(parseInt(input.value, 10))

      if (option) {
        option.classList.toggle('d-none', !isAllowed)
      }
      input.disabled = !isAllowed

      if (!isAllowed) {
        input.checked = false
      }
    })
  }

  /**
   * Payment ids linked to the delivery.
   *
   * @param {HTMLInputElement|null} deliveryInput
   * @returns {Array<number>}
   */
  allowedPaymentIds (deliveryInput) {
    if (!deliveryInput) return []

    return (deliveryInput.dataset.payments || '')
      .split(',')
      .map(value => parseInt(value, 10))
      .filter(value => Number.isInteger(value))
  }

  /**
   * First payment that is not disabled.
   *
   * @param {HTMLFormElement} form
   * @returns {HTMLInputElement|null}
   */
  firstAllowedPayment (form) {
    return [...form.querySelectorAll('input[name="payment_id"]')].find(input => !input.disabled) || null
  }

  /**
   * Checked radio of the field.
   *
   * @param {HTMLFormElement} form
   * @param {string} name - Field name
   * @returns {HTMLInputElement|null}
   */
  checkedInput (form, name) {
    return form.querySelector(`input[name="${name}"]:checked`)
  }

  /**
   * Silent draft write for automatic preselection (no toasts, no hooks).
   *
   * @param {Object<string, string|number>} fields - Field map
   * @returns {Promise<boolean>} true when the draft was saved
   */
  async saveDraftFields (fields) {
    try {
      const response = await this.order.set(fields)
      return Boolean(response && response.success)
    } catch (error) {
      console.error('[OrderUI] Preselect failed:', error)
      return false
    }
  }

  /**
   * Handler for regular fields (auto-save on change)
   *
   * @param {HTMLInputElement} input - Input field
   */
  initRegularInput (input) {
    input.addEventListener('change', async () => {
      const parent = input.closest('div')
      if (!parent) return

      parent.classList.remove('was-validated')
      input.classList.remove('is-invalid')
      input.removeAttribute('data-ms3-error')
      const feedback = parent.querySelector('.invalid-feedback')
      if (feedback) {
        feedback.textContent = ''
      }

      const value = input.type === 'checkbox' ? (input.checked ? '1' : '0') : input.value
      const response = await this.handleAdd(input.name, value)

      if (response.success) {
        parent.classList.add('was-validated')

        if (input.type !== 'checkbox' && response.data && response.data[input.name] !== undefined) {
          input.value = response.data[input.name]
        }

        // Delivery defines which payments remain available.
        if (input.name === 'delivery_id') {
          this.syncPaymentVisibility(input.form, input)
          if (!this.checkedInput(input.form, 'payment_id')) {
            const payment = this.firstAllowedPayment(input.form)
            if (payment && await this.saveDraftFields({ payment_id: payment.value })) {
              payment.checked = true
              await this.updateOrderCosts()
            }
          }
        }
      } else {
        parent.classList.add('was-validated')
        input.classList.add('is-invalid')
        input.setAttribute('data-ms3-error', '')

        if (feedback) {
          feedback.textContent = response.message || 'Validation error'
        }
      }
    })
  }

  /**
   * Handler for address field
   *
   * @param {HTMLInputElement} input - Address field
   */
  initAddressInput (input) {
    input.addEventListener('change', async () => {
      const parent = input.closest('div')
      if (!parent) return

      parent.classList.remove('was-validated')
      input.classList.remove('is-invalid')
      const feedback = parent.querySelector('.invalid-feedback')
      if (feedback) {
        feedback.textContent = ''
      }
    })
  }

  /**
   * Add/update order field
   *
   * @param {string} key - Field key
   * @param {string} value - Value
   * @returns {Promise<Object>}
   */
  async handleAdd (key, value) {
    const hookData = { key, value }
    await this.hooks.runHooks('beforeAddOrder', hookData)

    if (hookData.cancel) {
      return { success: false }
    }

    try {
      const response = await this.order.add(key, value)

      await this.hooks.runHooks('afterAddOrder', { key, value, response })

      if (response.success && response.message) {
        this.message.success(response.message)
      }

      if (!response.success && response.message) {
        this.message.error(response.message)
      }

      // Recalculate costs when delivery or payment changes
      if (response.success && ['delivery_id', 'payment_id'].includes(key)) {
        await this.updateOrderCosts()
      }

      return response
    } catch (error) {
      this.message.error('An error occurred')
      return { success: false, message: error.message }
    }
  }

  /**
   * Update order costs in DOM
   *
   * Fetches current costs from API and updates DOM elements
   */
  async updateOrderCosts () {
    try {
      const response = await this.order.getCost()

      if (response.success && response.data) {
        const { cost, cart_cost: cartCost, delivery_cost: deliveryCost } = response.data
        // Update cart cost
        const cartCostElement = document.querySelector(this.selectors.orderCartCost)
        if (cartCostElement && cartCost !== undefined) {
          cartCostElement.textContent = this.formatPrice(cartCost)
        }

        // Update delivery cost
        const deliveryCostElement = document.querySelector(this.selectors.orderDeliveryCost)
        if (deliveryCostElement && deliveryCost !== undefined) {
          deliveryCostElement.textContent = this.formatPrice(deliveryCost)
        }

        // Update total cost
        const totalCostElement = document.querySelector(this.selectors.orderCost)
        if (totalCostElement && cost !== undefined) {
          totalCostElement.textContent = this.formatPrice(cost)
        }

        await this.hooks.runHooks('afterUpdateOrderCosts', { cost, cart_cost: cartCost, delivery_cost: deliveryCost })
      }
    } catch (error) {
      console.error('[OrderUI] Failed to update order costs:', error)
    }
  }

  /**
   * Format numeric amount without currency (matches lightweight storefront display).
   *
   * @param {number} num - Parsed finite number
   * @returns {string}
   */
  formatPlainAmount (num) {
    return num % 1 === 0 ? num.toString() : num.toFixed(2).replace(/\.?0+$/, '')
  }

  /**
   * Format price for display (amount + optional currency from ms3Config).
   *
   * @param {number|string} price - Price value
   * @returns {string} Formatted price
   */
  formatPrice (price) {
    const num = parseFloat(price) || 0
    const str = this.formatPlainAmount(num)
    const sym = this.config?.currencySymbol ? String(this.config.currencySymbol) : ''
    if (!sym) {
      return str
    }
    const pos = this.config?.currencyPosition || 'after'
    return pos === 'before' ? `${sym} ${str}` : `${str} ${sym}`
  }

  /**
   * Submit order
   *
   * @returns {Promise<Object>}
   */
  async handleSubmit () {
    const hookData = {}
    await this.hooks.runHooks('beforeSubmitOrder', hookData)

    if (hookData.cancel) {
      return { success: false }
    }

    try {
      const response = await this.order.submit()

      await this.hooks.runHooks('afterSubmitOrder', { response })

      if (response.success && response.data && response.data.redirect) {
        window.location.href = response.data.redirect
        return response
      }

      if (response.success && response.message) {
        this.message.success(response.message)
      }

      if (!response.success && response.message) {
        this.message.error(response.message)

        // Check response.errors first (legacy/third-party), then response.data (current API for BUSINESS_RULE)
        const errorFields = (response.errors && Array.isArray(response.errors))
          ? response.errors
          : (response.data && Array.isArray(response.data) ? response.data : null)

        if (errorFields) {
          this.highlightErrors(errorFields)
        }
      }

      return response
    } catch (_error) {
      this.message.error('Order submission error')
      return { success: false }
    }
  }

  /**
   * Clear order
   *
   * @returns {Promise<Object>}
   */
  async handleClean () {
    const hookData = {}
    await this.hooks.runHooks('beforeCleanOrder', hookData)

    if (hookData.cancel) {
      return { success: false }
    }

    try {
      const response = await this.order.clean()

      await this.hooks.runHooks('afterCleanOrder', { response })

      if (response.success && response.message) {
        this.message.success(response.message)
      }

      if (!response.success && response.message) {
        this.message.error(response.message)
      }

      if (response.success) {
        document.querySelectorAll(this.selectors.formOrder).forEach(form => {
          form.reset()
        })
        document.dispatchEvent(new CustomEvent('ms3:cart:updated'))
      }

      return response
    } catch (_error) {
      this.message.error('Order clearing error')
      return { success: false }
    }
  }

  /**
   * Highlight fields with errors
   *
   * @param {Array<string>} errors - Array of field names with errors
   */
  highlightErrors (errors) {
    document.querySelectorAll(this.selectors.fieldError).forEach(element => {
      element.removeAttribute('data-ms3-error')
      element.classList.remove('ms3_field_error')
    })

    errors.forEach(fieldName => {
      const selectorList = [
        `[name="${fieldName}"]`,
        `[name="address_${fieldName}"]`,
        `[name="order_${fieldName}"]`,
      ]

      selectorList.forEach(selector => {
        const field = document.querySelector(selector)
        if (field) {
          field.setAttribute('data-ms3-error', '')
          field.classList.add('ms3_field_error')

          field.addEventListener('focus', function removeError () {
            field.removeAttribute('data-ms3-error')
            field.classList.remove('ms3_field_error')
            field.removeEventListener('focus', removeError)
          }, { once: true })
        }
      })
    })
  }
}
