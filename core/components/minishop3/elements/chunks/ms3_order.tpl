{if $isCartEmpty}
    {* Пустая корзина - показываем приглашение перейти в каталог *}
    <div class="empty-cart-message text-center py-5">
        <div class="mb-4">
            <i class="bi bi-cart-x text-muted empty-cart-icon"></i>
        </div>
        <h3 class="mb-3">{'ms3_frontend_cart_empty' | lexicon}</h3>
        <p class="text-muted mb-4">{'ms3_frontend_cart_empty_desc' | lexicon}</p>
        <a href="/" class="btn btn-primary btn-lg">
            <i class="bi bi-shop me-2"></i>
            {'ms3_frontend_go_to_catalog' | lexicon}
        </a>
    </div>
{else}
<form class="ms3_form ms3_order_form" method="post" data-ms3-form="order">
    {* Секция 1: Контактные данные и способы оплаты *}
    <div class="row g-4 mb-4">
        {* Контактные данные *}
        <div class="col-12 col-lg-6">
            <div class="order-section">
                <h4>
                    <i class="bi bi-person me-2 text-primary"></i>
                    {'ms3_frontend_credentials' | lexicon}
                </h4>

                {foreach ['first_name','last_name','email','phone'] as $field}
                    <div class="mb-3">
                        <label class="form-label" for="{$field | e}">
                            {('ms3_frontend_' ~ $field) | lexicon} <span class="required-star">*</span>
                        </label>
                        <input type="text" id="{$field | e}" placeholder="{('ms3_frontend_' ~ $field) | lexicon}"
                            name="{$field | e}" value="{$form[$field] | e}"
                            class="form-control">
                        <div class="invalid-feedback"></div>
                    </div>
                {/foreach}

                <div class="mb-3">
                    <label class="form-label" for="comment">
                        {'ms3_frontend_comment' | lexicon}
                    </label>
                    <textarea name="comment" id="comment" placeholder="{'ms3_frontend_comment' | lexicon}"
                        rows="3"
                        class="form-control">{$form.comment | e}</textarea>
                    <div class="invalid-feedback"></div>
                </div>
            </div>
        </div>

        {* Способы оплаты *}
        <div class="col-12 col-lg-6">
            <div class="order-section">
                <h4>
                    <i class="bi bi-credit-card me-2 text-primary"></i>
                    {'ms3_frontend_payments' | lexicon}
                </h4>

                <div class="payment-methods">
                    {foreach $payments as $payment}
                        <div class="form-check payment-option">
                            <input class="form-check-input" type="radio" name="payment_id"
                                   id="payment_{$payment.id | e}" value="{$payment.id | e}"
                                   {if $order.payment_id == $payment.id}checked{/if}>
                            <label class="form-check-label w-100" for="payment_{$payment.id | e}">
                                <div class="d-flex align-items-center">
                                    {if $payment.logo?}
                                        <img src="{$payment.logo | e}" alt="{$payment.name | lexicon | e}" title="{$payment.name | lexicon | e}" class="payment-logo me-3"/>
                                    {/if}
                                    <div class="flex-grow-1">
                                        <div class="payment-name fw-semibold">{$payment.name | lexicon | e}</div>
                                        {if $payment.description?}
                                            <div class="payment-desc small text-muted mt-1">{$payment.description | e}</div>
                                        {/if}
                                    </div>
                                </div>
                            </label>
                            <div class="invalid-feedback"></div>
                        </div>
                    {/foreach}
                </div>
            </div>
        </div>
    </div>

    {* Секция 2: Доставка и адрес *}
    <div class="row g-4 mb-4">
        {* Способы доставки *}
        <div class="col-12 col-lg-6">
            <div class="order-section" id="deliveries">
                <h4>
                    <i class="bi bi-truck me-2 text-primary"></i>
                    {'ms3_frontend_deliveries' | lexicon}
                </h4>

                <div class="delivery-methods">
                    {foreach $deliveries as $delivery}
                        <div class="form-check delivery-option">
                            <input class="form-check-input" type="radio" name="delivery_id"
                                   id="delivery_{$delivery.id | e}" value="{$delivery.id | e}"
                                   {if $order.delivery_id == $delivery.id}checked{/if}>
                            <label class="form-check-label w-100" for="delivery_{$delivery.id | e}">
                                <div class="d-flex align-items-center">
                                    {if $delivery.logo?}
                                        <img src="{$delivery.logo | e}" alt="{$delivery.name | lexicon | e}" title="{$delivery.name | lexicon | e}" class="delivery-logo me-3"/>
                                    {/if}
                                    <div class="flex-grow-1">
                                        <div class="delivery-name fw-semibold">{$delivery.name | lexicon | e}</div>
                                        {if $delivery.description?}
                                            <div class="delivery-desc small text-muted mt-1">{$delivery.description | e}</div>
                                        {/if}
                                    </div>
                                </div>
                            </label>
                            <div class="invalid-feedback"></div>
                        </div>
                    {/foreach}
                </div>
            </div>
        </div>

        {* Адрес доставки *}
        <div class="col-12 col-lg-6">
            <div class="order-section">
                <h4>
                    <i class="bi bi-geo-alt me-2 text-primary"></i>
                    {'ms3_frontend_address' | lexicon}
                </h4>

                {* Выбор сохранённого адреса (показывается только для авторизованных клиентов) *}
                {if $isCustomerAuth && $addresses && count($addresses) > 0}
                <div class="mb-3" id="ms3-saved-addresses-block">
                    <label class="form-label" for="saved_address_id">
                        {'ms3_frontend_saved_addresses' | lexicon}
                    </label>
                    <select name="saved_address_id" id="saved_address_id" class="form-select">
                        <option value="">{'ms3_frontend_address_new' | lexicon}</option>
                        {foreach $addresses as $address}
                        {* 15 = JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT: апостроф и кавычки не рвут атрибут *}
                        <option value="{$address.id | e}" data-address='{$address | json_encode : 15}'>
                            {if $address.name}{$address.name | e}{else}{$address.city | e}, {$address.street | e}, д. {$address.building | e}{/if}
                        </option>
                        {/foreach}
                    </select>
                    <div class="form-text">{'ms3_frontend_saved_addresses_help' | lexicon}</div>
                </div>
                {/if}

                <div class="row g-2">
                    <div class="col-4">
                        <label class="form-label" for="index">
                            {('ms3_frontend_index') | lexicon} <span class="required-star">*</span>
                        </label>
                        <input type="text" id="index" placeholder="{('ms3_frontend_index') | lexicon}"
                            name="index" value="{$form.index | e}"
                            class="form-control">
                        <div class="invalid-feedback"></div>
                    </div>
                    <div class="col-8">
                        <label class="form-label" for="region">
                            {('ms3_frontend_region') | lexicon} <span class="required-star">*</span>
                        </label>
                        <input type="text" id="region" placeholder="{('ms3_frontend_region') | lexicon}"
                            name="region" value="{$form.region | e}"
                            class="form-control">
                        <div class="invalid-feedback"></div>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="city">
                        {('ms3_frontend_city') | lexicon} <span class="required-star">*</span>
                    </label>
                    <input type="text" id="city" placeholder="{('ms3_frontend_city') | lexicon}"
                        name="city" value="{$form.city | e}"
                        class="form-control">
                    <div class="invalid-feedback"></div>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="street">
                        {('ms3_frontend_street') | lexicon} <span class="required-star">*</span>
                    </label>
                    <input type="text" id="street" placeholder="{('ms3_frontend_street') | lexicon}"
                        name="street" value="{$form.street | e}"
                        class="form-control">
                    <div class="invalid-feedback"></div>
                </div>

                <div class="row g-2">
                    <div class="col-6">
                        <label class="form-label" for="building">
                            {('ms3_frontend_building') | lexicon} <span class="required-star">*</span>
                        </label>
                        <input type="text" id="building" placeholder="{('ms3_frontend_building') | lexicon}"
                            name="building" value="{$form.building | e}"
                            class="form-control">
                        <div class="invalid-feedback"></div>
                    </div>
                    <div class="col-2">
                        <label class="form-label" for="entrance">
                            {('ms3_frontend_entrance') | lexicon}
                        </label>
                        <input type="text" id="entrance" placeholder="№"
                            name="entrance" value="{$form.entrance | e}"
                            class="form-control">
                        <div class="invalid-feedback"></div>
                    </div>
                    <div class="col-2">
                        <label class="form-label" for="floor">
                            {('ms3_frontend_floor') | lexicon}
                        </label>
                        <input type="text" id="floor" placeholder="№"
                            name="floor" value="{$form.floor | e}"
                            class="form-control">
                        <div class="invalid-feedback"></div>
                    </div>
                    <div class="col-2">
                        <label class="form-label" for="room">
                            {('ms3_frontend_room') | lexicon}
                        </label>
                        <input type="text" id="room" placeholder="№"
                            name="room" value="{$form.room | e}"
                            class="form-control">
                        <div class="invalid-feedback"></div>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="text_address">
                        {('ms3_frontend_text_address') | lexicon}
                    </label>
                    <textarea name="text_address" id="text_address" placeholder="{'ms3_frontend_text_address' | lexicon}"
                        rows="2"
                        class="form-control">{$form.text_address | e}</textarea>
                    <div class="invalid-feedback"></div>
                    <div class="form-text">Укажите дополнительную информацию для доставки</div>
                </div>

                {* Чекбокс "Сохранить адрес" (показывается только для авторизованных клиентов) *}
                {if $isCustomerAuth}
                <div class="mb-0" id="ms3-save-address-block">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="save_address" id="save_address" value="1">
                        <label class="form-check-label" for="save_address">
                            {'ms3_frontend_save_address' | lexicon}
                        </label>
                    </div>
                    <div class="form-text">{'ms3_frontend_save_address_help' | lexicon}</div>
                </div>
                {/if}
            </div>
        </div>
    </div>
</form>

{* Итоговая панель с ценой и кнопками *}
<div class="order-summary">
    <div class="row align-items-center g-3">
        <div class="col-12 col-md-6">
            <div class="cost-breakdown">
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Товары:</span>
                    <span class="fw-semibold">
                        <span id="ms3_order_cart_cost">{$order.cart_cost_formatted}</span>
                    </span>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span class="text-muted">Доставка:</span>
                    <span class="fw-semibold">
                        <span id="ms3_order_delivery_cost">{$order.delivery_cost_formatted}</span>
                    </span>
                </div>
                <hr class="my-2">
                <div class="d-flex justify-content-between">
                    <span class="h5 mb-0">{'ms3_frontend_order_cost' | lexicon}:</span>
                    <span class="h4 mb-0 text-primary">
                        <span id="ms3_order_cost">{$order.cost_formatted}</span>
                    </span>
                </div>
            </div>
        </div>
        <div class="col-12 col-md-6">
            <div class="d-flex gap-2 justify-content-md-end">
                <form class="ms3_form" data-ms3-form="order">
                    <input type="hidden" name="ms3_action" value="order/clean">
                    <button type="button" class="btn btn-outline-danger ms3_link">
                        <i class="bi bi-x-circle me-1"></i>
                        {'ms3_frontend_order_cancel' | lexicon}
                    </button>
                </form>
                <form class="ms3_form" data-ms3-form="order">
                    <input type="hidden" name="ms3_action" value="order/submit">
                    <button type="submit" class="btn btn-lg btn-primary">
                        <i class="bi bi-check-circle me-2"></i>
                        {'ms3_frontend_order_submit' | lexicon}
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>
{/if}

