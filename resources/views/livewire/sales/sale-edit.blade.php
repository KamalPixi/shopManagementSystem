<div>
    @include('includes.breadcrumb', ['data' => ['Sales' => route('sales.index'), 'Edit Sale #' . $sale->receipt_no => '']])

    <div wire:loading.flex wire:target="updateSale,addCustomItem">
        @include('includes.spinner')
    </div>

    @include('includes.alert')

    @php
        $currencySymbol = $shop?->currency['symbol'] ?? '€';
    @endphp

    {{-- Header Banner --}}
    <div class="row mb-4">
        <div class="col-12">
            <div class="card border-0 shadow components-section">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h1 class="h5 mb-0 d-flex align-items-center">
                            <i class="fa-solid fa-pen-to-square me-2 text-primary"></i> {{ __('Edit Sale:') }} <span class="badge bg-primary ms-2">{{ $sale->receipt_no }}</span>
                        </h1>
                        <a href="{{ route('sales.index') }}" class="btn btn-sm btn-outline-secondary">
                            <i class="fa-solid fa-arrow-left me-1"></i> {{ __('Back to Sales') }}
                        </a>
                    </div>

                    <div class="row align-items-end g-3">
                        <div class="col-lg-9 col-md-8 col-12">
                            <form wire:submit.prevent="add" class="m-0 p-0" id="sale_edit_barcode_form">
                                <div>
                                    <label class="form-label mb-1 fw-bold" for="sale_edit_barcode_input">{{ __('Add Item (Barcode / SKU / SerialNo)') }}</label>
                                    <input 
                                        wire:model="identifier" 
                                        wire:keydown.enter.prevent="add"
                                        type="text" 
                                        id="sale_edit_barcode_input"
                                        class="form-control m-0" 
                                        style="height: 42px; line-height: 42px;" 
                                        autocomplete="off"
                                        tabindex="1"
                                        placeholder="{{ __('Scan barcode or enter SKU / Serial number') }}"
                                    >
                                    <button type="submit" class="d-none" tabindex="-1"></button>
                                </div>
                            </form>
                        </div>
                        <div class="col-lg-3 col-md-4 col-12">
                            <button 
                                wire:click="openCustomModal" 
                                type="button" 
                                tabindex="-1"
                                class="btn btn-info text-white w-100 d-inline-flex align-items-center justify-content-center" 
                                style="height: 42px;"
                            >
                                <i class="fa-solid fa-plus-circle me-2"></i> {{ __('+ Custom Item') }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Custom Item Modal --}}
    @if ($showCustomModal)
    <div class="modal fade show d-block" tabindex="-1" style="background-color: rgba(15, 23, 42, 0.6); backdrop-filter: blur(2px);" aria-modal="true" role="dialog">
        <div class="modal-dialog modal-dialog-centered" style="max-width: 620px;">
            <div class="modal-content border-0 shadow-lg rounded-3">
                <div class="modal-header bg-gray-800 text-white py-3 px-4 rounded-top-3">
                    <h5 class="modal-title h6 mb-0 text-white d-flex align-items-center">
                        <i class="fa-solid fa-tag me-2 text-primary"></i> {{ __('Add Custom Item') }}
                    </h5>
                    <button wire:click="closeCustomModal" type="button" class="btn-close btn-close-white"></button>
                </div>
                <form wire:submit.prevent="addCustomItem" autocomplete="off">
                    <div class="modal-body p-4">
                        <div class="mb-3 position-relative">
                            <label class="form-label fw-bold small mb-1">{{ __('Item or Service Name') }} <span class="text-danger">*</span></label>
                            <input wire:model.live.debounce.150ms="custom_item_name"
                                   type="text"
                                   class="form-control"
                                   placeholder="{{ __('e.g., Screen Repair, Cleaning, Service charge...') }}"
                                   autocomplete="off"
                                   autocapitalize="off"
                                   autocorrect="off"
                                   spellcheck="false"
                                   name="custom_item_edit_input_{{ time() }}"
                                   id="custom_item_name_edit_input"
                                   data-lpignore="true"
                                   data-1p-ignore
                                   required>
                            <small class="text-muted" style="font-size: 0.72rem;">{{ __('Type letters to search previously used items or add a brand new one.') }}</small>
                            @error('custom_item_name') <span class="text-danger small d-block">{{ $message }}</span> @enderror

                            {{-- Autocomplete Dropdown (Google Search style) --}}
                            @if ($show_custom_suggestions && count($custom_item_suggestions) > 0)
                                <div class="position-absolute start-0 end-0 bg-white border rounded-3 mt-1"
                                     style="z-index: 1060; max-height: 250px; overflow-y: auto; box-shadow: none;">
                                    <div class="px-3 py-1.5 bg-light border-bottom d-flex justify-content-between align-items-center">
                                        <small class="text-uppercase fw-bold text-muted" style="font-size: 0.68rem; letter-spacing: 0.05em;">
                                            <i class="fa-solid fa-clock-rotate-left me-1"></i>{{ __('Previously Used Items / Services') }}
                                        </small>
                                        <button type="button" wire:click="hideCustomSuggestions" class="btn btn-link btn-sm p-0 text-muted text-decoration-none" style="font-size: 0.75rem;">
                                            {{ __('Close') }} &times;
                                        </button>
                                    </div>
                                    <ul class="list-group list-group-flush mb-0">
                                        @foreach ($custom_item_suggestions as $suggestion)
                                            <li wire:key="edit-sugg-{{ $suggestion['id'] }}"
                                                wire:click="selectCustomSuggestion({{ $suggestion['id'] }})"
                                                class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2 px-3 border-0 border-bottom cursor-pointer"
                                                style="cursor: pointer; transition: background 0.15s ease;">
                                                <div class="d-flex align-items-center gap-2 overflow-hidden me-2">
                                                    <i class="fa-solid fa-arrow-turn-up text-primary small fa-rotate-90"></i>
                                                    <div class="text-truncate">
                                                        <span class="fw-semibold text-dark">{{ $suggestion['name'] }}</span>
                                                        @if (!empty($suggestion['category']))
                                                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1" style="font-size: 0.65rem;">{{ $suggestion['category']['name'] }}</span>
                                                        @endif
                                                        @if (!empty($suggestion['warranty_description']))
                                                            <small class="text-muted d-block" style="font-size: 0.72rem;">{{ \Illuminate\Support\Str::limit($suggestion['warranty_description'], 40) }}</small>
                                                        @endif
                                                    </div>
                                                </div>
                                                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                                    @if ((float) $suggestion['price'] > 0)
                                                        <span class="badge bg-success-subtle text-success border border-success-subtle font-monospace fw-bold">
                                                            {{ number_format($suggestion['price'], 2) }}
                                                        </span>
                                                    @endif
                                                </div>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6 col-12">
                                <label class="form-label fw-bold small mb-1"><i class="fa-solid fa-tags me-1 text-primary"></i>{{ __('Category') }}</label>
                                <select wire:model="custom_category_id" class="form-select">
                                    <option value="">{{ __('-- Select Category (Optional) --') }}</option>
                                    @foreach ($categories as $cat)
                                        <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                    @endforeach
                                </select>
                                @error('custom_category_id') <span class="text-danger small">{{ $message }}</span> @enderror
                            </div>
                            <div class="col-md-6 col-12">
                                <label class="form-label fw-bold small mb-1">{{ __('Warranty Plan') }}</label>
                                <select wire:model.live="custom_warranty_id" class="form-select">
                                    <option value="">{{ __('No Warranty') }}</option>
                                    @foreach ($warranties as $warranty)
                                        <option value="{{ $warranty->id }}">{{ $warranty->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6 col-12">
                                <label class="form-label fw-bold small mb-1">{{ __('Sale Price') }} <span class="text-danger">*</span></label>
                                <input wire:model="custom_price" type="number" step="any" min="0" class="form-control text-end" placeholder="0" required onfocus="this.select()">
                            </div>
                            <div class="col-md-6 col-12">
                                <label class="form-label fw-bold small mb-1">{{ __('Cost Price') }}</label>
                                <input wire:model="custom_purchase_price" type="number" step="any" min="0" class="form-control text-end" placeholder="0" onfocus="this.select()">
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6 col-12">
                                <label class="form-label fw-bold small mb-1">{{ __('Quantity') }} <span class="text-danger">*</span></label>
                                <input wire:model="custom_quantity" type="number" min="1" class="form-control text-center fw-bold" required placeholder="0">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small mb-1">{{ __('Warranty Description') }}</label>
                            <input wire:model="custom_warranty_description" type="text" class="form-control">
                        </div>

                        <div class="row">
                            <div class="col-6">
                                <div class="form-check">
                                    <input wire:model="custom_is_vatable" class="form-check-input" type="checkbox" id="c_vat">
                                    <label class="form-check-label small fw-bold" for="c_vat">{{ __('VAT\'able') }}</label>
                                </div>
                            </div>
                            <div class="col-6">
                                <div class="form-check">
                                    <input wire:model="custom_show_warranty_on_receipt" class="form-check-input" type="checkbox" id="c_warr">
                                    <label class="form-check-label small fw-bold" for="c_warr">{{ __('Show Warranty on Receipt') }}</label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer bg-light py-2 px-4 rounded-bottom-3 d-flex justify-content-between">
                        <button wire:click="closeCustomModal" type="button" class="btn btn-outline-secondary px-4">{{ __('Cancel') }}</button>
                        <button type="submit" class="btn btn-primary px-4">{{ __('Add to Sale') }}</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    {{-- Items List --}}
    <div class="card border-0 shadow mb-4">
        <div class="card-body">
            @if (!empty($errorMessage))
                <div class="alert alert-danger alert-dismissible fade show d-flex align-items-center justify-content-between mb-3" role="alert">
                    <div class="d-flex align-items-center">
                        <i class="fa-solid fa-triangle-exclamation me-2"></i>
                        <div>{{ $errorMessage }}</div>
                    </div>
                    <button type="button" wire:click="$set('errorMessage', '')" class="btn-close"></button>
                </div>
            @endif

            <div class="mb-4 table-responsive">
                <table class="table table-centered table-nowrap mb-2 rounded">
                    <thead class="thead-light">
                        <tr>
                            <th class="border-0 rounded-start">#</th>
                            <th class="border-0 text-start" style="width: 27%;">{{ __('Product / Item') }}</th>
                            <th class="border-0 text-center" style="width: 7%;">{{ __('VAT?') }}</th>
                            <th class="border-0 text-center" style="width: 10%;">{{ __('Attributes') }}</th>
                            <th class="border-0 text-center" style="width: 15%;">{{ __('Warranty & Print Options') }}</th>
                            <th class="border-0 text-center" style="width: 13%;">{{ __('Sale Price') }}</th>
                            <th class="border-0 text-center" style="width: 9%;">{{ __('Discount') }}</th>
                            <th class="border-0 text-center" style="width: 7%;">{{ __('Qty') }}</th>
                            <th class="border-0 text-center" style="width: 9%;">{{ __('Total') }}</th>
                            <th class="border-0 text-end rounded-end" style="width: 3%;">-</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sale_items as $itemKey => $item)
                        @php
                            $prod = !empty($item['product_id']) ? collect($products)->firstWhere('id', $item['product_id']) : null;
                        @endphp
                        <tr wire:key="tr_key_{{ $itemKey }}">
                            <td>{{ $loop->iteration }}</td>
                            <td class="fw-bold align-items-center lh-1"> 
                                {{ $item['item_name'] ?? ($prod?->name ?? 'Item') }}
                                @if (!empty($item['is_custom']))
                                    <span class="badge bg-info text-white ms-1" style="font-size: 0.65rem;">{{ __('Custom') }}</span>
                                    <span class="badge bg-danger-subtle text-danger border border-danger-subtle ms-1" style="font-size: 0.62rem;" title="{{ __('You can update the cost price for this custom service in the Price column') }}">
                                        <i class="fa-solid fa-pen me-1"></i>{{ __('Editable Cost') }}
                                    </span>
                                    <div class="mt-1 d-flex align-items-center gap-1">
                                        <label class="small text-muted mb-0" style="font-size: 0.68rem;"><i class="fa-solid fa-tags me-1 text-primary"></i>{{ __('Category') }}:</label>
                                        <select wire:model.live="sale_items.{{ $itemKey }}.category_id" class="form-select form-select-sm py-0 px-1" style="font-size: 0.72rem; width: auto; max-width: 170px;">
                                            <option value="">{{ __('-- None / Other --') }}</option>
                                            @foreach ($categories as $cat)
                                                <option value="{{ $cat->id }}">{{ $cat->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @else
                                    @php
                                        $catName = null;
                                        if (!empty($item['category_id'])) {
                                            $catName = collect($categories)->firstWhere('id', $item['category_id'])?->name;
                                        }
                                        $catName = $catName ?? ($prod?->category?->name ?? null);
                                    @endphp
                                    @if ($catName)
                                        <small class="text-muted d-block mt-1" style="font-size: 0.72rem;">
                                            <i class="fa-solid fa-tag me-1 text-secondary"></i>{{ $catName }}
                                        </small>
                                    @endif
                                @endif

                                @if (!empty($item['serial_no']))
                                    <div class="mt-1 d-flex align-items-center">
                                        <small class="text-muted me-2 font-monospace">SN: {{ $item['serial_no'] }}</small>
                                        <label class="form-check-label text-muted" style="font-size: 0.7rem; cursor: pointer;">
                                            <input type="checkbox" wire:model.live="sale_items.{{ $itemKey }}.show_serial_on_receipt" class="form-check-input" style="width: 13px; height: 13px;">
                                            {{ __('Show SN on Receipt') }}
                                        </label>
                                    </div>
                                @endif

                                @if (!empty($item['sku']))
                                    <small class="text-muted d-block" style="font-size: 0.72rem;">SKU: {{ $item['sku'] }}</small>
                                @endif
                            </td>

                            {{-- Freedom for VATable --}}
                            <td class="text-center align-middle">
                                <div class="form-check d-inline-block">
                                    <input type="checkbox" wire:model.live="sale_items.{{ $itemKey }}.is_vatable" class="form-check-input" style="width: 17px; height: 17px; cursor: pointer;">
                                </div>
                                <br>
                                @if (!empty($item['is_vatable']))
                                    <span class="badge bg-success" style="font-size: 0.65rem;">+VAT</span>
                                @else
                                    <span class="badge bg-secondary" style="font-size: 0.65rem;">No VAT</span>
                                @endif
                            </td>

                            <td class="fw-bold lh-1 text-center">
                                @if (!empty($item['variation_name']))
                                    <span class="badge bg-light text-dark border">{{ $item['variation_name'] }}</span>
                                @else
                                    <span class="text-muted">-</span>
                                @endif
                            </td>

                            <td>
                                <select wire:model.live="sale_items.{{$itemKey}}.warranty_id" class="form-select form-select-sm mb-1">
                                    <option value="">- {{ __('No Warranty') }} -</option>
                                    @foreach ($warranties as $warranty)
                                        <option value="{{ $warranty->id }}">{{ $warranty->name }}</option>
                                    @endforeach
                                </select>
                                <input wire:model.live="sale_items.{{$itemKey}}.warranty_description" type="text" class="form-control form-control-sm text-muted mb-1" placeholder="{{ __('Warranty terms') }}" style="font-size: 0.72rem;">
                                @if (!empty($item['warranty_id']) || !empty($item['warranty_description']))
                                    <label class="form-check-label text-muted" style="font-size: 0.7rem; cursor: pointer;">
                                        <input type="checkbox" wire:model.live="sale_items.{{ $itemKey }}.show_warranty_on_receipt" class="form-check-input" style="width: 13px; height: 13px;">
                                        {{ __('Print Warranty on Receipt') }}
                                    </label>
                                @endif
                            </td>

                            <td>
                                <div class="mb-1">
                                    <label class="small text-muted mb-0 d-block text-start" style="font-size: 0.65rem;">{{ __('Sell Price') }}</label>
                                    <input wire:model.live="sale_items.{{$itemKey}}.price" type="number" step="0.01" min="0" class="form-control form-control-sm text-end fw-bold" placeholder="0.00">
                                </div>
                                @if (!empty($item['is_custom']))
                                    <div class="mt-1">
                                        <label class="small text-danger fw-bold mb-0 d-block text-start" style="font-size: 0.65rem;" title="{{ __('Custom item cost price (buying price)') }}">
                                            <i class="fa-solid fa-tag me-1"></i>{{ __('Cost Price') }}
                                        </label>
                                        <input wire:model.live="sale_items.{{$itemKey}}.purchase_price" type="number" step="0.01" min="0" class="form-control form-control-sm text-end border-danger font-monospace" placeholder="0.00" title="{{ __('Cost price (buying price) for this custom item') }}">
                                    </div>
                                @else
                                    <div class="mt-1 text-end">
                                        <small class="text-muted" style="font-size: 0.68rem;" title="{{ __('Cost price from stock') }}">
                                            {{ __('Cost') }}: {{ $currencySymbol }}{{ number_format((float) ($item['purchase_price'] ?? 0), 2) }}
                                        </small>
                                    </div>
                                @endif
                            </td>

                            <td>
                                <input wire:model.live="sale_items.{{$itemKey}}.discount" type="number" step="0.01" class="form-control form-control-sm text-end" placeholder="0">
                            </td>

                            <td>
                                <input wire:model.live="sale_items.{{$itemKey}}.quantity" type="number" min="1" class="form-control form-control-sm text-center fw-bold" placeholder="0">
                            </td>

                            <td>
                                <input wire:model="sale_items.{{$itemKey}}.total" type="number" readonly class="form-control form-control-sm text-end fw-bold" placeholder="0">
                            </td>

                            <td class="text-center px-0">
                                <a class="dropdown-item text-danger text-center rounded p-1" wire:click="delete('{{ $itemKey }}')" wire:confirm="{{ __('Remove this item from the sale?') }}" href="#">
                                    <i class="fas fa-trash"></i>
                                </a>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="10" class="text-center text-muted py-4">{{ __('No items in this sale.') }}</td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Payment & Totals Bottom Area --}}
            <div class="row g-3">
                <div class="col-lg-6 col-12">
                    <div class="card border border-light-subtle bg-light p-3 rounded h-100">
                        <h6 class="fw-bold mb-3 d-flex align-items-center">
                            <i class="fa-solid fa-credit-card me-2 text-primary"></i> {{ __('Payment Information') }}
                        </h6>

                        <div class="form-check mb-2">
                            <input id="edit-split" wire:model.live="is_split_payment" class="form-check-input" type="checkbox" @disabled($sale->isSplitPayment())>
                            <label for="edit-split" class="form-check-label">{{ __('Split Payment') }}</label>
                        </div>
                        @if ($is_split_payment)
                            <div class="mb-3">
                                @foreach ($paymentMethods as $method)
                                    <label for="split-{{ $method->code }}" class="small">{{ __($method->name) }}</label>
                                    <div class="input-group input-group-sm mb-1">
                                        <input id="split-{{ $method->code }}" wire:model.live="split_payments.{{ $method->code }}.amount" min="0" step="0.01" type="number" class="form-control">
                                        <button type="button" wire:click="fillPaymentRemainder('{{ $method->code }}')" class="btn btn-outline-secondary">{{ __('Fill Remaining') }}</button>
                                    </div>
                                    <input wire:model="split_payments.{{ $method->code }}.reference" aria-label="{{ __('Payment Reference') }} {{ $method->name }}" placeholder="{{ __('Payment Reference') }}" class="form-control form-control-sm mb-2">
                                @endforeach
                            </div>
                        @else
                        <div class="mb-3">
                            <label class="small fw-bold mb-1">{{ __('Payment Method') }} <span class="text-danger">*</span></label>
                            <div class="btn-group w-100" role="group">
                                @foreach ($paymentMethods as $method)
                                    <input type="radio" wire:model.live="payment_method" class="btn-check" name="edit_pay_method" id="pay_{{ $method->code }}" value="{{ $method->code }}" autocomplete="off">
                                    <label class="btn btn-outline-primary fw-bold" for="pay_{{ $method->code }}">{{ __($method->name) }}</label>
                                @endforeach
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="small fw-bold mb-1">{{ __('Payment Reference') }} <small class="text-muted fw-normal">({{ __('Optional') }})</small></label>
                            <input wire:model="payment_reference" type="text" class="form-control form-control-sm" placeholder="{{ __('e.g. Card TXN / Bank Reference') }}">
                        </div>

                        @endif
                        @error('split_payments') <p class="text-danger small">{{ $message }}</p> @enderror
                        @error('payment_method') <p class="text-danger small">{{ $message }}</p> @enderror
                        @error('sale_items') <p class="text-danger small">{{ $message }}</p> @enderror
                        @foreach ($errors->get('sale_items.*') as $messages)
                            @foreach ($messages as $message) <div class="text-danger small">{{ $message }}</div> @endforeach
                        @endforeach

                        <div class="mb-3">
                            <label class="small fw-bold mb-1">{{ __('Payment Attachment') }}</label>
                            @if ($existing_attachment)
                                <div class="mb-1">
                                    <a href="{{ asset($existing_attachment) }}" target="_blank" class="small text-primary">
                                        <i class="fa-solid fa-paperclip me-1"></i> {{ __('View Existing Attachment') }}
                                    </a>
                                </div>
                            @endif
                            <input wire:model="payment_attachment" type="file" accept="image/*,application/pdf" class="form-control form-control-sm">
                        </div>

                        <div class="row g-2 pt-2 border-top">
                            <div class="col-6">
                                <label class="small fw-bold mb-1">{{ __('Customer Name') }}</label>
                                <input wire:model.live="customer_name" type="text" class="form-control form-control-sm">
                            </div>
                            <div class="col-6">
                                <label class="small fw-bold mb-1">{{ __('Phone Number') }}</label>
                                <input wire:model="customer_phone_no" type="text" class="form-control form-control-sm">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-6 col-12">
                    <div class="card border border-light-subtle bg-light p-3 rounded h-100 d-flex flex-column justify-content-between">
                        <table class="w-100 mb-3">
                            <tr>
                                <td class="text-end fw-bold py-1" style="width: 70%;">{{ __('Subtotal excl. tax') }}:</td>
                                <td class="py-1">
                                    <input wire:model="subtotal" readonly type="number" class="fw-bold text-end form-control form-control-sm bg-white" placeholder="0">
                                </td>
                            </tr>
                            <tr>
                                <td class="text-end fw-bold py-1">{{ __('Discount applied') }}:</td>
                                <td class="py-1">
                                    <input wire:model.live="discount" readonly type="number" class="fw-bold text-end form-control form-control-sm bg-white" placeholder="0">
                                </td>
                            </tr>
                            <tr>
                                <td class="text-end fw-bold py-1">
                                    {{ $shop?->tax_label ?? 'GST' }} <span class="small text-muted">({{ $shop?->gst_percent }}% {{ __('included in price') }})</span>:
                                </td>
                                <td class="py-1">
                                    <input wire:model.live="gst" readonly type="number" class="fw-bold text-end form-control form-control-sm bg-white" placeholder="0">
                                </td>
                            </tr>
                            <tr class="border-top">
                                <td class="text-end fw-bold fs-5 py-2 text-dark">{{ __('Grand Total') }}:</td>
                                <td class="py-2">
                                    <input wire:model.live="grand_total" readonly type="number" class="fs-5 fw-bold text-end form-control form-control-sm bg-white text-primary border-primary" placeholder="0">
                                </td>
                            </tr>
                            <tr>
                                <td class="text-end small text-muted py-1">{{ __('Estimated Profit') }}:</td>
                                <td class="py-1 text-end">
                                    <span class="font-monospace fw-bold {{ (float) $estimated_profit >= 0 ? 'text-success' : 'text-danger' }}" style="font-size: 0.88rem;">
                                        {{ $currencySymbol }}{{ $estimated_profit }}
                                    </span>
                                </td>
                            </tr>
                        </table>

                        <div class="d-flex gap-2">
                            <a href="{{ route('sales.index') }}" class="btn btn-outline-secondary w-30 py-2">{{ __('Cancel') }}</a>
                            <button wire:click="updateSale" type="button" class="btn btn-success w-70 py-2 fw-bold shadow-sm">
                                <i class="fa-solid fa-save me-1"></i> {{ __('Save Sale Changes') }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
