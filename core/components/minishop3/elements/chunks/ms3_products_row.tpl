<div class="col-12 col-sm-6 col-md-4 col-lg-3 mb-4 ms3-product-card" data-product-id="{$id}" data-ms3-product-card>
    <div class="card h-100 border-0 shadow-sm product-card" itemtype="http://schema.org/Product" itemscope>
        <meta itemprop="description" content="{($description ?: $pagetitle) | e}">
        <meta itemprop="name" content="{$pagetitle | e}">

        {* Изображение товара с hover эффектом *}
        <div class="position-relative overflow-hidden d-flex align-items-center justify-content-center product-image-wrapper">
            <a href="/{$id | url}" class="d-block product-image-link w-100 h-100 d-flex align-items-center justify-content-center">
                {if $thumb?}
                    <img src="{$thumb | e}" class="product-image" alt="{$pagetitle | e}" title="{$pagetitle | e}" itemprop="image"/>
                {else}
                    <img src="{'assets_url' | option}components/minishop3/img/web/ms3_small.png"
                         srcset="{'assets_url' | option}components/minishop3/img/web/ms3_small@2x.png 2x"
                         class="product-image" alt="{$pagetitle | e}" title="{$pagetitle | e}"/>
                {/if}
            </a>

            {* Статус наличия: остаток, а не вес товара *}
            <div class="position-absolute top-0 start-0 m-2">
                {if $stock? && $stock >= 1}
                    <span class="badge bg-success bg-opacity-90 text-white px-2 py-1 rounded-1">
                        <svg width="12" height="12" fill="currentColor" class="me-1">
                            <use href="#icon-check"/>
                        </svg>
                        В наличии
                    </span>
                {else}
                    <span class="badge bg-secondary bg-opacity-75 text-white px-2 py-1 rounded-1">Под заказ</span>
                {/if}
            </div>

            {* Скидка и бейджи *}
            <div class="position-absolute top-0 end-0 m-2 d-flex flex-column gap-1 align-items-end">
                {if $discount > 0}
                    <span class="badge bg-danger text-white px-2 py-1 rounded-1 fs-6 fw-bold">
                        -{$discount}%
                    </span>
                {/if}
                {if $new?}
                    <span class="badge bg-primary bg-opacity-90 text-white px-2 py-1 rounded-1">NEW</span>
                {/if}
                {if $popular?}
                    <span class="badge bg-warning bg-opacity-90 text-dark px-2 py-1 rounded-1">
                        <svg width="12" height="12" fill="currentColor">
                            <use href="#icon-fire"/>
                        </svg>
                        ХИТ
                    </span>
                {/if}
                {if $favorite?}
                    <span class="badge bg-danger bg-opacity-90 text-white px-2 py-1 rounded-1">
                        FAV
                    </span>
                {/if}
            </div>
        </div>

        {* Содержимое карточки *}
        <div class="card-body d-flex flex-column p-3" itemtype="http://schema.org/Offer" itemprop="offers" itemscope>
            <meta itemprop="price" content="{$price}">
            <meta itemprop="priceCurrency" content="RUB">
            {if $stock? && $stock >= 1}
                <link itemprop="availability" href="http://schema.org/InStock"/>
            {else}
                {* Zero stock is still orderable (backorder) when inventory is off. *}
                <link itemprop="availability" href="http://schema.org/BackOrder"/>
            {/if}
            <link itemprop="url" href="{$id | url : ['scheme' => 'full']}"/>

            {* Производитель и артикул в одной строке *}
            <div class="d-flex justify-content-between align-items-center mb-2">
                {if $vendor_name?}
                    <small class="text-muted text-uppercase fw-semibold product-vendor">
                        {$vendor_name | e}
                    </small>
                {/if}
                {if $article?}
                    <small class="text-muted product-article">
                        арт. {$article | e}
                    </small>
                {/if}
            </div>

            {* Название товара *}
            <h6 class="card-title mb-2 flex-grow-1">
                <a href="/{$id | url}" class="text-decoration-none text-dark product-title">
                    {$pagetitle | e}
                </a>
            </h6>

            {* Краткие характеристики (если есть) *}
            {if $color || $size}
                <div class="mb-2 pb-2 border-bottom">
                    <div class="d-flex flex-wrap gap-1 product-options">
                        {if $color}
                            {foreach $color as $opt}
                                {if $opt@index < 3}
                                    <span class="badge bg-light text-dark border">{$opt | e}</span>
                                {/if}
                            {/foreach}
                            {if ($color | length) > 3}
                                <span class="badge bg-light text-muted border">+{($color | length) - 3}</span>
                            {/if}
                        {/if}
                        {if $size}
                            {foreach $size as $opt}
                                {if $opt@index < 3}
                                    <span class="badge bg-light text-dark border">{$opt | e}</span>
                                {/if}
                            {/foreach}
                            {if ($size | length) > 3}
                                <span class="badge bg-light text-muted border">+{($size | length) - 3}</span>
                            {/if}
                        {/if}
                    </div>
                </div>
            {/if}

            {* Дополнительная информация *}
            <div class="mb-3">
                <div class="d-flex flex-wrap gap-2 product-meta">
                    {if $weight > 0?}
                        <span>
                            <svg width="14" height="14" fill="currentColor" class="me-1">
                                <use href="#icon-box"/>
                            </svg>
                            {$weight} кг
                        </span>
                    {/if}
                    <span>
                        <svg width="14" height="14" fill="currentColor" class="me-1">
                            <use href="#icon-truck"/>
                        </svg>
                        1-3 дня
                    </span>
                </div>
            </div>

            {* Цена и кнопка *}
            <div class="mt-auto">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <div>
                        {if $old_price? && $old_price > 0}
                            <div class="text-decoration-line-through text-muted small mb-1 product-old-price">
                                {$old_price}
                            </div>
                        {/if}
                        <div class="fw-bold text-primary product-price">
                            {$price}
                        </div>
                    </div>
                </div>

                {* Форма добавления в корзину (показывается когда товара НЕТ в корзине) *}
                <form method="post" class="ms3_form ms3-add-to-cart position-relative" data-cart-state="add" data-ms3-form>
                    <input type="hidden" name="id" value="{$id}">
                    <input type="hidden" name="count" value="1">
                    <input type="hidden" name="ms3_action" value="cart/add">

                    <div class="d-grid gap-2">
                        <button class="btn btn-primary btn-sm fw-semibold" type="submit">
                            <svg width="16" height="16" fill="currentColor" class="me-1">
                                <use href="#icon-cart"/>
                            </svg>
                            {'ms3_cart_add' | lexicon}
                        </button>
                    </div>
                </form>

                {* Форма изменения количества (показывается когда товар ЕСТЬ в корзине) *}
                <form method="post" class="ms3_form ms3-cart-controls position-relative" data-cart-state="change" data-ms3-form>
                    <input type="hidden" name="product_key" value="">
                    <input type="hidden" name="ms3_action" value="cart/change">

                    <div class="d-flex align-items-center justify-content-between gap-2">
                        <div class="btn-group btn-group-sm flex-grow-1" role="group">
                            <button class="btn btn-outline-primary qty-btn dec-qty" type="button" data-ms3-qty="dec">
                                −
                            </button>
                            <input type="number" name="count" value="1" min="0"
                                   class="form-control form-control-sm qty-input text-center border-primary" data-ms3-qty="input">
                            <button class="btn btn-outline-primary qty-btn inc-qty" type="button" data-ms3-qty="inc">
                                +
                            </button>
                        </div>
                        <span class="badge bg-success text-white cart-status-badge">
                            ✓ {'ms3_cart_in_cart' | lexicon}
                        </span>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>
