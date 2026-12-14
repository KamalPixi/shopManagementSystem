<div>
    @include('includes.breadcrumb', ['data' => ['Pos' => '']])

    <div wire:loading.flex wire:target="sale,create,delete,edit,update">
        @include('includes.spinner')
    </div>

    @include('includes.alert')

    <dialog id="pos_remove_item_dialog" wire:ignore class="border-0 rounded-3 shadow p-4" aria-labelledby="pos_remove_item_title">
        <form method="dialog">
            <h2 id="pos_remove_item_title" class="h5 mb-4">{{ __('Remove this item?') }}</h2>
            <div class="d-flex justify-content-end gap-2">
                <button type="submit" value="cancel" class="btn btn-outline-secondary" autofocus>{{ __('Cancel') }}</button>
                <button type="submit" value="remove" class="btn btn-danger">{{ __('Delete') }}</button>
            </div>
        </form>
    </dialog>

    {{-- ── SALE SUCCESS OVERLAY ──────────────────────────────────────── --}}
    {{-- Shown after every completed sale. Does NOT auto-close.           --}}
    {{-- Staff must click "Print Receipt" or "Close" manually.           --}}
    @if ($showSaleSuccess)
    <div
        style="position:fixed;inset:0;background:rgba(0,0,0,0.55);z-index:99990;display:flex;align-items:center;justify-content:center;padding:1rem;"
        wire:key="sale-success-overlay"
    >
        <div class="card border-0 shadow-lg text-center" style="width:100%;max-width:480px;border-radius:1rem;overflow:hidden;">

            {{-- Green header bar --}}
            <div class="bg-success text-white px-4 pt-4 pb-3">
                <div class="mb-2" style="font-size:3rem;line-height:1;">&#10004;</div>
                <h5 class="fw-bold mb-1">{{ __('Sale Completed!') }}</h5>
                <div class="opacity-75 small">{{ $lastReceiptNo }}</div>
            </div>

            {{-- Body --}}
            <div class="card-body px-4 py-3">
                <div class="mb-3">
                    <span class="text-muted small">{{ __('Total Charged') }}</span>
                    <div class="fw-bold fs-4 text-dark">
                        {{ $shop?->currency['symbol'] ?? '€' }}{{ $lastSaleTotal }}
                    </div>
                </div>

                <div class="d-grid gap-2">
                    {{-- English / French thermal receipt choices --}}
                    <div class="row g-2">
                        <div class="col-6">
                            <button type="button" class="btn btn-dark w-100 fw-bold py-3 text-nowrap"
                                wire:click="printSaleReceiptPos({{ $lastSaleId }}, 'en')"
                                wire:loading.attr="disabled" wire:target="printSaleReceiptPos">
                                <span wire:loading.remove wire:target="printSaleReceiptPos"><i class="fa-solid fa-print me-1"></i>{{ __('English receipt') }}</span>
                                <span wire:loading wire:target="printSaleReceiptPos"><span class="spinner-border spinner-border-sm me-1"></span>{{ __('Printing…') }}</span>
                            </button>
                        </div>
                        <div class="col-6">
                            <button type="button" class="btn btn-outline-dark w-100 fw-bold py-3 text-nowrap"
                                wire:click="printSaleReceiptPos({{ $lastSaleId }}, 'fr')"
                                wire:loading.attr="disabled" wire:target="printSaleReceiptPos">
                                <span wire:loading.remove wire:target="printSaleReceiptPos"><i class="fa-solid fa-print me-1"></i>{{ __('French receipt') }}</span>
                                <span wire:loading wire:target="printSaleReceiptPos"><span class="spinner-border spinner-border-sm me-1"></span>{{ __('Printing…') }}</span>
                            </button>
                        </div>
                    </div>
                    {{-- Close --}}
                    <button
                        type="button"
                        class="btn btn-outline-secondary fw-semibold py-2"
                        wire:click="dismissSaleSuccess"
                    >
                        <i class="fa-solid fa-xmark me-1"></i>{{ __('Close') }}
                    </button>
                </div>
            </div>

        </div>
    </div>
    @endif
    {{-- ─────────────────────────────────────────────────────────────── --}}

    @php
        $currencySymbol = $shop?->currency['symbol'] ?? '€';
        $needsPreviousDayClose = !empty($overdueSession);
        $needsTodayOpen = empty($todaySession) && empty($needsPreviousDayClose);
        $registerBlocked = $needsPreviousDayClose || empty($todaySession);
    @endphp

    {{-- Register Status Warning Banner --}}
    @if ($needsPreviousDayClose)
        <div class="alert alert-danger d-flex align-items-center justify-content-between shadow-sm mb-4 py-2 px-3" role="alert">
            <div class="d-flex align-items-center">
                <i class="fa-solid fa-triangle-exclamation me-2 fs-5"></i>
                <div>
                    <strong>{{ __('Unclosed Register from :date', ['date' => $overdueSession->opened_at->format('d M Y')]) }}:</strong>
                    {{ __('Yesterday\'s register must be counted and closed before opening today\'s register or completing sales.') }}
                </div>
            </div>
            <button wire:click="openClosePreviousDayModal" type="button" class="btn btn-sm btn-danger text-white fw-bold text-nowrap ms-3">
                {{ __('Close Yesterday\'s Register') }}
            </button>
        </div>
    @elseif ($needsTodayOpen)
        <div class="alert alert-warning d-flex align-items-center justify-content-between shadow-sm mb-4 py-2 px-3" role="alert">
            <div class="d-flex align-items-center">
                <i class="fa-solid fa-cash-register me-2 fs-5"></i>
                <div>
                    <strong>{{ __('Today\'s Register Not Opened Yet') }}:</strong>
                    {{ __('Please enter today\'s opening cash balance to enable sales.') }}
                </div>
            </div>
            <button wire:click="openRegisterModal" type="button" class="btn btn-sm btn-warning text-dark fw-bold text-nowrap ms-3">
                {{ __('Enter Opening Balance') }}
            </button>
        </div>
    @endif

    {{-- Scan & Custom Item Bar --}}
    <div class="row mb-4">
        <div class="col-12">
            <div class="card border-0 shadow components-section">
                <div class="card-body">
                    <div class="row align-items-end g-3">
                        <div class="col-lg-9 col-md-8 col-12">
                            <form wire:submit.prevent="add" onsubmit="return false;" class="m-0 p-0" id="pos_barcode_form">
                                <div>
                                    <label class="form-label mb-1 fw-bold" for="pos_barcode_input">{{ __('Barcode / SKU / SerialNo*') }}</label>
                                    <input 
                                        wire:model="identifier" 
                                        type="text" 
                                        id="pos_barcode_input"
                                        class="form-control m-0" 
                                        style="height: 42px; line-height: 42px; box-sizing: border-box;" 
                                        autofocus 
                                        autocomplete="off"
                                        placeholder="{{ __('Scan barcode or enter SKU / Serial number') }}"
                                    >
                                    <div id="pos_scan_error" wire:ignore class="small text-danger mt-2" role="status" hidden>
                                        {{ __('Could not confirm the scan. Check the cart before scanning again.') }}
                                    </div>
                                </div>
                            </form>
                        </div>
                        <div class="col-lg-3 col-md-4 col-12">
                            <button 
                                wire:click="openCustomModal" 
                                type="button" 
                                tabindex="-1"
                                class="btn btn-info text-white w-100 d-inline-flex align-items-center justify-content-center text-nowrap shadow-sm m-0" 
                                style="height: 42px; line-height: 1; box-sizing: border-box; white-space: nowrap;"
                            >
                                <i class="fa-solid fa-plus-circle me-2"></i> {{ __('+ Custom Item') }}
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if ($pendingVariationProductId)
        @php
$pendingProduct = \App\Models\Product::with('variations')->find($pendingVariationProductId)
@endphp
        @if ($pendingProduct)
            <div class="card border-info shadow-sm mb-4">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div><strong>{{ $pendingProduct->name }}</strong><span class="text-muted ms-2">{{ __('Select a variation to add to cart') }}</span></div>
                        <button type="button" wire:click="cancelVariationSelection" class="btn btn-sm btn-outline-secondary">{{ __('Cancel') }}</button>
                    </div>
                    <div class="row g-2">
                        @forelse ($pendingProduct->variations as $variation)
                            <div class="col-12 col-md-6 col-xl-3">
                                <button type="button" wire:click="selectVariation({{ $variation->id }})" class="btn {{ $variation->quantity < 1 ? 'btn-outline-danger opacity-75' : 'btn-outline-primary' }} w-100 text-start h-100 position-relative" @disabled($variation->quantity < 1)>
                                    <div class="d-flex justify-content-between align-items-start">
                                        <strong class="d-block">{{ $variation->variation_name }}</strong>
                                        @if ($variation->quantity < 1)
                                            <span class="badge bg-danger text-white ms-1" style="font-size: 0.65rem;">{{ __('Out of Stock') }}</span>
                                        @endif
                                    </div>
                                    <small class="d-block text-muted">{{ $variation->sku ?: $pendingProduct->sku }}</small>
                                    <div class="mt-1 d-flex justify-content-between align-items-center">
                                        <span class="fw-semibold">€{{ number_format($variation->price, 2) }}</span>
                                        <span class="{{ $variation->quantity < 1 ? 'text-danger fw-bold' : 'text-muted' }}" style="font-size: 0.78rem;">
                                            {{ __('Stock') }}: {{ $variation->quantity }}
                                        </span>
                                    </div>
                                </button>
                            </div>
                        @empty
                            <div class="col-12 text-muted">{{ __('No variations configured.') }}</div>
                        @endforelse
                    </div>
                </div>
            </div>
        @endif
    @endif

    {{-- Custom Item Modal --}}
    @if ($showCustomModal)
    <div class="modal fade show d-block" tabindex="-1" style="background-color: rgba(15, 23, 42, 0.7); backdrop-filter: blur(3px);" aria-modal="true" role="dialog">
        <div class="modal-dialog modal-dialog-centered" style="max-width: 680px;">
            <div class="modal-content border-0 shadow-lg rounded-3">
                <div class="modal-header bg-gray-800 text-white py-3 px-4 rounded-top-3">
                    <h5 class="modal-title h6 mb-0 text-white fw-bold">
                        {{ __('Add Custom Item / Service') }}
                    </h5>
                    <button wire:click="closeCustomModal" type="button" class="btn-close btn-close-white" aria-label="{{ __('Cancel') }}"></button>
                </div>
                <form wire:submit.prevent="addCustomItem" autocomplete="off">
                    <div class="modal-body p-4">
                        <div class="mb-3 position-relative">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label fw-bold small text-dark mb-0">{{ __('Item or Service Name') }} <span class="text-danger">*</span></label>
                                @if ($show_custom_suggestions && count($custom_item_suggestions) > 0)
                                    <span class="small text-muted" style="font-size: 0.72rem;">
                                        </i>{{ count($custom_item_suggestions) }} {{ __('suggestions') }}
                                    </span>
                                @endif
                            </div>
                            <input 
                                wire:model.live.debounce.150ms="custom_item_name" 
                                type="text" 
                                class="form-control" 
                                placeholder=""
                                autocomplete="off"
                                autocapitalize="off"
                                autocorrect="off"
                                spellcheck="false"
                                name="custom_item_input_{{ time() }}"
                                id="custom_item_name_input"
                                data-lpignore="true"
                                data-1p-ignore
                                autofocus 
                                required>
                            @error('custom_item_name') <span class="text-danger small d-block mt-1">{{ $message }}</span> @enderror

                            {{-- Google search style floating suggestions dropdown --}}
                            @if ($show_custom_suggestions && count($custom_item_suggestions) > 0)
                                <div class="position-absolute w-100 rounded-3 border bg-white mt-1 z-3" style="max-height: 260px; overflow-y: auto; z-index: 1060; box-shadow: none;">
                                    <div class="px-3 py-1 bg-light border-bottom d-flex justify-content-between align-items-center" style="font-size: 0.72rem;">
                                        <span class="text-muted fw-bold text-uppercase">
                                            <i class="fa-solid fa-clock-rotate-left me-1 text-primary"></i>{{ __('Previously Used Items / Services') }}
                                        </span>
                                        <button type="button" wire:click="hideCustomSuggestions" class="btn btn-link btn-xs p-0 text-muted text-decoration-none" style="font-size: 0.7rem;">
                                            {{ __('Close') }} &times;
                                        </button>
                                    </div>
                                    <ul class="list-group list-group-flush mb-0">
                                        @foreach ($custom_item_suggestions as $suggestion)
                                            <li wire:key="custom_sug_{{ $suggestion['id'] }}"
                                                wire:click="selectCustomSuggestion({{ $suggestion['id'] }})"
                                                class="list-group-item list-group-item-action d-flex justify-content-between align-items-center py-2 px-3 border-bottom"
                                                style="cursor: pointer;">
                                                <div class="d-flex align-items-center text-truncate me-2">
                                                    <span class="badge bg-secondary-subtle text-secondary rounded-circle me-2 p-1" style="width: 22px; height: 22px; display: inline-flex; align-items: center; justify-content: center;">
                                                        <i class="fa-solid fa-arrow-turn-up text-muted" style="transform: rotate(90deg); font-size: 0.65rem;"></i>
                                                    </span>
                                                    <div>
                                                        <span class="fw-bold text-dark d-block">{{ $suggestion['name'] }}</span>
                                                        @if (!empty($suggestion['category']))
                                                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size: 0.65rem;">{{ $suggestion['category']['name'] }}</span>
                                                        @endif
                                                        @if (!empty($suggestion['warranty_description']))
                                                            <small class="text-muted d-block" style="font-size: 0.72rem;">{{ \Illuminate\Support\Str::limit($suggestion['warranty_description'], 40) }}</small>
                                                        @endif
                                                    </div>
                                                </div>
                                                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                                    @if ((float) $suggestion['price'] > 0)
                                                        <span class="badge bg-success-subtle text-success border border-success-subtle font-monospace fw-bold">
                                                            {{ $currencySymbol }}{{ number_format($suggestion['price'], 2) }}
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
                                <label class="form-label fw-bold small text-dark mb-1">
                                    <i class="fa-solid fa-tags text-primary me-1"></i>{{ __('Category') }}
                                </label>
                                <select wire:model="custom_category_id" class="form-select">
                                    <option value="">{{ __('-- Select Category (Optional) --') }}</option>
                                    @foreach ($categories as $category)
                                        <option value="{{ $category->id }}">{{ $category->name }}</option>
                                    @endforeach
                                </select>
                                @error('custom_category_id') <span class="text-danger small">{{ $message }}</span> @enderror
                            </div>

                            <div class="col-md-6 col-12">
                                <label class="form-label fw-bold small text-dark mb-1">{{ __('Warranty Plan') }} <small class="text-muted fw-normal">({{ __('Optional') }})</small></label>
                                <select wire:model.live="custom_warranty_id" class="form-select">
                                    <option value="">{{ __('No Warranty / Standard') }}</option>
                                    @foreach ($warranties as $warranty)
                                        <option value="{{ $warranty->id }}">{{ $warranty->name }}</option>
                                    @endforeach
                                </select>
                                @error('custom_warranty_id') <span class="text-danger small">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-6 col-12">
                                <label class="form-label fw-bold small text-dark mb-1">{{ __('Sale Price') }} ({{ $currencySymbol }}) <span class="text-danger">*</span></label>
                                <input wire:model="custom_price" type="number" step="any" min="0" class="form-control font-monospace" placeholder="0" required onfocus="this.select()">
                                @error('custom_price') <span class="text-danger small">{{ $message }}</span> @enderror
                            </div>

                            <div class="col-md-6 col-12">
                                <label class="form-label fw-bold small text-dark mb-1">{{ __('Cost / Purchase Price') }} ({{ $currencySymbol }}) <small class="text-muted fw-normal">({{ __('Optional') }})</small></label>
                                <input wire:model="custom_purchase_price" type="number" step="any" min="0" class="form-control font-monospace" placeholder="0" onfocus="this.select()">
                                @error('custom_purchase_price') <span class="text-danger small">{{ $message }}</span> @enderror
                            </div>
                        </div>

                        <div class="row g-3 mb-3">
                            <div class="col-md-4 col-12">
                                <label class="form-label fw-bold small text-dark mb-1">{{ __('Quantity') }} <span class="text-danger">*</span></label>
                                <input wire:model="custom_quantity" type="number" min="1" class="form-control text-center fw-bold" required>
                                @error('custom_quantity') <span class="text-danger small">{{ $message }}</span> @enderror
                            </div>

                            <div class="col-md-8 col-12">
                                <label class="form-label fw-bold small text-dark mb-1">{{ __('Warranty Terms / Description on Receipt') }} <small class="text-muted fw-normal">({{ __('Optional') }})</small></label>
                                <input wire:model="custom_warranty_description" type="text" class="form-control">
                            </div>
                        </div>

                        <div class="row g-2 p-3 bg-light rounded border">
                            <div class="col-md-6 col-12">
                                <div class="form-check m-0">
                                    <input wire:model="custom_is_vatable" class="form-check-input" type="checkbox" id="custom_is_vatable" style="cursor: pointer;">
                                    <label class="form-check-label fw-bold small text-dark ms-1" for="custom_is_vatable" style="cursor: pointer;">
                                        {{ __('Subject to VAT / TVA') }}
                                    </label>
                                </div>
                            </div>
                            <div class="col-md-6 col-12">
                                <div class="form-check m-0">
                                    <input wire:model="custom_show_warranty_on_receipt" class="form-check-input" type="checkbox" id="custom_show_warranty" style="cursor: pointer;">
                                    <label class="form-check-label fw-bold small text-dark ms-1" for="custom_show_warranty" style="cursor: pointer;">
                                        {{ __('Print Warranty on Receipt') }}
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer bg-light py-2 px-4 rounded-bottom-3 d-flex justify-content-between">
                        <button wire:click="closeCustomModal" type="button" class="btn btn-outline-secondary px-4">{{ __('Cancel') }}</button>
                        <button type="submit" class="btn btn-primary px-4 fw-bold shadow-sm">
                            {{ __('Add to Cart') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    {{-- Daily Cash Register Opening Balance Modal (Mandatory to Proceed) --}}
    @if ($showOpenRegisterModal)
    <div class="modal fade show d-block" tabindex="-1" style="background-color: rgba(15, 23, 42, 0.65); backdrop-filter: blur(3px);" aria-modal="true" role="dialog">
        <div class="modal-dialog modal-dialog-centered" style="max-width: 500px;">
            <div class="modal-content border-0 shadow-lg rounded-3">
                <div class="modal-header bg-gray-800 text-white py-3 px-4 rounded-top-3">
                    <h5 class="modal-title h6 mb-0 text-white d-flex align-items-center">
                        <i class="fa-solid fa-cash-register me-2 text-warning"></i> {{ __('Enter Today\'s Opening Balance') }}
                    </h5>
                    <button wire:click="closeRegisterModal" type="button" class="btn-close btn-close-white" aria-label="{{ __('Close') }}"></button>
                </div>
                <form wire:submit.prevent="submitOpeningBalance">
                    <div class="modal-body p-4">
                        <div class="alert alert-warning d-flex align-items-center mb-3 py-2 px-3 small" role="alert">
                            <i class="fa-solid fa-triangle-exclamation me-2 fs-6"></i>
                            <div>{{ __('You must enter today\'s opening cash balance before you can process sales.') }}</div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small mb-1">{{ __('Opening Cash in Drawer (:currency)', ['currency' => $currencySymbol]) }} <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-light fw-bold">{{ $currencySymbol }}</span>
                            <input wire:model="pos_opening_balance" type="number" step="0.01" min="0" class="form-control form-control-lg text-end fw-bold" placeholder="0" autofocus required>
                            </div>
                            @if($suggested_opening_balance > 0)
                                <small class="text-muted">{{ __('Suggested from last closing balance: :amount', ['amount' => number_format($suggested_opening_balance, 2)]) }}</small>
                            @endif
                            @error('pos_opening_balance') <span class="text-danger small">{{ $message }}</span> @enderror
                        </div>

                        <div class="mb-2">
                            <label class="form-label fw-bold small mb-1">{{ __('Opening Notes / Remark') }} <small class="text-muted">({{ __('Optional') }})</small></label>
                            <textarea wire:model="pos_opening_note" class="form-control" rows="2" placeholder="{{ __('e.g. Starting float in coins & small notes') }}"></textarea>
                            @error('pos_opening_note') <span class="text-danger small">{{ $message }}</span> @enderror
                        </div>
                    </div>
                    <div class="modal-footer bg-light py-2 px-4 rounded-bottom-3 d-flex justify-content-between">
                        <button wire:click="closeRegisterModal" type="button" class="btn btn-outline-secondary px-4">{{ __('Cancel') }}</button>
                        <button type="submit" class="btn btn-success text-white px-4 fw-bold shadow-sm">
                            <i class="fa-solid fa-check me-1"></i> {{ __('Open Register & Continue') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    {{-- Option B: Force Close Previous Day's Unclosed Register Modal --}}
    @if ($showClosePreviousDayModal)
    <div class="modal fade show d-block" tabindex="-1" style="background-color: rgba(15, 23, 42, 0.7); backdrop-filter: blur(3px);" aria-modal="true" role="dialog">
        <div class="modal-dialog modal-dialog-centered" style="max-width: 520px;">
            <div class="modal-content border-0 shadow-lg rounded-3">
                <div class="modal-header bg-danger text-white py-3 px-4 rounded-top-3">
                    <h5 class="modal-title h6 mb-0 text-white d-flex align-items-center">
                        <i class="fa-solid fa-lock me-2"></i> {{ __('Unclosed Register From Previous Day') }}
                    </h5>
                    <button wire:click="closeClosePreviousDayModal" type="button" class="btn-close btn-close-white" aria-label="{{ __('Close') }}"></button>
                </div>
                <form wire:submit.prevent="submitClosePreviousDay">
                    <div class="modal-body p-4">
                        <div class="alert alert-danger d-flex align-items-center mb-3 py-2 px-3 small" role="alert">
                            <i class="fa-solid fa-triangle-exclamation me-2 fs-5"></i>
                            <div>
                                <strong>{{ __('Action Required:') }}</strong>
                                {{ __('A cash register opened on :date (:time) was left unclosed. You must count and close that drawer before opening today\'s register or processing new sales.', [
                                    'date' => $overdueSession?->opened_at->format('d M Y') ?? 'Yesterday',
                                    'time' => $overdueSession?->opened_at->format('h:i A') ?? ''
                                ]) }}
                            </div>
                        </div>

                        <div class="alert alert-info py-2 mb-3">
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="fw-bold">{{ __('Expected Cash From Yesterday:') }}</span>
                                <span class="fs-5 fw-bold">{{ $currencySymbol }}{{ number_format($overdueExpected, 2) }}</span>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-bold small mb-1">{{ __('Actual Counted Cash In Drawer') }} <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-light fw-bold">{{ $currencySymbol }}</span>
                                <input wire:model.live="pos_closing_balance" type="number" step="0.01" min="0" class="form-control form-control-lg text-end fw-bold" placeholder="0" autofocus required>
                            </div>
                            <div class="mt-2">
                                @if ($overdueDifference == 0)
                                    <span class="badge bg-success">{{ __('Balances perfectly (Diff: 0.00)') }}</span>
                                @elseif ($overdueDifference > 0)
                                    <span class="badge bg-info text-white">{{ __('Cash Over: +') }}{{ $currencySymbol }}{{ number_format($overdueDifference, 2) }}</span>
                                @else
                                    <span class="badge bg-danger">{{ __('Cash Short: ') }}{{ $currencySymbol }}{{ number_format($overdueDifference, 2) }}</span>
                                @endif
                            </div>
                            @error('pos_closing_balance') <span class="text-danger small d-block">{{ $message }}</span> @enderror
                        </div>

                        <div class="mb-2">
                            <label class="form-label fw-bold small mb-1">{{ __('Closing Notes / Reason for Delayed Close') }} <small class="text-muted">({{ __('Optional') }})</small></label>
                            <textarea wire:model="pos_closing_note" class="form-control" rows="2" placeholder="{{ __('Explain any discrepancy or reason why drawer was not closed last night...') }}"></textarea>
                            @error('pos_closing_note') <span class="text-danger small">{{ $message }}</span> @enderror
                        </div>
                    </div>
                    <div class="modal-footer bg-light py-2 px-4 rounded-bottom-3 d-flex justify-content-between">
                        <button wire:click="closeClosePreviousDayModal" type="button" class="btn btn-outline-secondary px-4">{{ __('Cancel') }}</button>
                        <button type="submit" class="btn btn-danger text-white px-4 fw-bold shadow-sm">
                            <i class="fa-solid fa-lock me-1"></i> {{ __('Close Yesterday & Proceed To Today') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    {{-- Items List Card --}}
    <div class="card border-0 shadow mb-4">
        <div class="card-body">

            <div class="mb-4 table-responsive">
                <table class="table table-centered table-nowrap mb-2 rounded align-middle">
                    <thead class="thead-light">
                        <tr>
                            <th class="border-0 rounded-start" style="width: 3%;">#</th>
                            <th class="border-0 text-start" style="width: 32%;">{{ __('Product / Item') }}</th>
                            <th class="border-0 text-start" style="width: 24%;">{{ __('Warranty & Tax') }}</th>
                            <th class="border-0 text-end" style="width: 15%;">{{ __('Price & Disc') }}</th>
                            <th class="border-0 text-center" style="width: 12%;">{{ __('Qty') }}</th>
                            <th class="border-0 text-end rounded-end" style="width: 14%;">{{ __('Total') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($sale_items as $itemKey => $item)
                        @php
                            $prod = !empty($item['product_id']) ? collect($products)->firstWhere('id', $item['product_id']) : null;
                            $availableStock = null;
                            if (!empty($item['product_variation_id'])) {
                                $availableStock = $item['stock'] ?? \App\Models\ProductVariation::where('id', $item['product_variation_id'])->value('quantity');
                            } elseif (!empty($item['product_id'])) {
                                $availableStock = $item['stock'] ?? ($prod?->quantity ?? \App\Models\Product::where('id', $item['product_id'])->value('quantity'));
                            }
                        @endphp
                        <tr wire:key="tr_key_{{ $itemKey }}">
                            <td class="text-muted fw-bold">{{ $loop->iteration }}</td>
                            <td class="py-2 text-start">
                                <div class="d-flex align-items-center flex-wrap gap-1 mb-1">
                                    <span class="fw-bold text-dark fs-6">
                                        @if (!empty($item['variation_name']) && $prod?->name)
                                            {{ $prod->name }}
                                        @else
                                            {{ $item['item_name'] ?? ($prod?->name ?? 'Item') }}
                                        @endif
                                    </span>
                                    @if (!empty($item['is_custom']))
                                        <span class="badge bg-secondary text-white ms-1" style="font-size: 0.7rem; font-weight: 600;">{{ __('Custom') }}</span>
                                    @endif
                                    @if (!empty($item['variation_name']))
                                        <span class="badge bg-primary text-white ms-1" style="font-size: 0.72rem; font-weight: 600;">{{ $item['variation_name'] }}</span>
                                    @endif
                                </div>

                                <div class="d-flex align-items-center flex-wrap gap-2 text-muted" style="font-size: 0.75rem;">
                                    @if (!empty($item['sku']))
                                        <span><i class="fa-solid fa-barcode text-gray-400 me-1"></i><span class="font-monospace">{{ $item['sku'] }}</span></span>
                                    @endif

                                    @if (!empty($item['serial_no']))
                                        <span class="d-inline-flex align-items-center font-monospace bg-gray-100 px-1 py-0 rounded border">
                                            SN: {{ $item['serial_no'] }}
                                        </span>
                                        <label class="form-check-label text-muted d-inline-flex align-items-center gap-1 ms-1" style="font-size: 0.7rem; cursor: pointer;">
                                            <input type="checkbox" wire:model.live="sale_items.{{ $itemKey }}.show_serial_on_receipt" class="form-check-input mt-0" style="width: 12px; height: 12px;">
                                            {{ __('On Receipt') }}
                                        </label>
                                    @endif
                                </div>

                                {{-- Legacy product attributes if non-variant --}}
                                @if ($prod && $prod->attributes_and_values && empty($item['product_variation_id']))
                                <div class="mt-2 p-2 bg-light rounded border">
                                    @foreach ($prod->attributes_and_values as $att_and_values)
                                        <div class="d-flex align-items-center justify-content-between mb-1 gap-2">
                                            <small class="text-muted">{{ ucfirst($att_and_values['name']) }}:</small>
                                            <select style="max-width: 140px;" wire:model="sale_items.{{$itemKey}}.attributes_and_values.{{$att_and_values['name']}}" class="form-select form-select-sm py-0">
                                                <option value="-" selected>-</option>
                                                @foreach ($att_and_values['values'] as $value)
                                                    <option wire:key="att_select_{{$value}}" value="{{$value}}">{{ucfirst($value)}}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    @endforeach
                                </div>
                                @endif
                            </td>

                            {{-- Warranty & Tax --}}
                            <td class="py-2 text-start">
                                <div class="d-flex align-items-center gap-2 mb-1">
                                    <div class="flex-grow-1">
                                        <select wire:model.live="sale_items.{{$itemKey}}.warranty_id" class="form-select form-select-sm py-1" style="font-size: 0.78rem;">
                                            <option value="">{{ __('No Warranty') }}</option>
                                            @foreach ($warranties as $warranty)
                                                <option value="{{ $warranty->id }}">{{ $warranty->name }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div>
                                        <div class="form-check m-0" title="{{ __('Toggle VAT') }}">
                                            <input type="checkbox" wire:model.live="sale_items.{{ $itemKey }}.is_vatable" class="form-check-input" id="vat_{{ $itemKey }}" style="cursor: pointer;">
                                            <label class="form-check-label badge {{ !empty($item['is_vatable']) ? 'bg-success' : 'bg-secondary' }}" for="vat_{{ $itemKey }}" style="cursor: pointer; font-size: 0.65rem;">
                                                {{ !empty($item['is_vatable']) ? 'VAT' : 'NO VAT' }}
                                            </label>
                                        </div>
                                    </div>
                                </div>

                                <div class="d-flex align-items-center gap-1">
                                    <input wire:model.live="sale_items.{{$itemKey}}.warranty_description" type="text" class="form-control form-control-sm text-muted" placeholder="{{ __('Warranty terms/notes') }}" style="font-size: 0.73rem;">
                                    @if (!empty($item['warranty_id']) || !empty($item['warranty_description']))
                                        <label class="form-check-label text-muted d-inline-flex align-items-center gap-1 text-nowrap ms-1" style="font-size: 0.7rem; cursor: pointer;" title="{{ __('Print Warranty on Receipt') }}">
                                            <input type="checkbox" wire:model.live="sale_items.{{ $itemKey }}.show_warranty_on_receipt" class="form-check-input mt-0" style="width: 12px; height: 12px;">
                                            <span>{{ __('Print') }}</span>
                                        </label>
                                    @endif
                                </div>
                            </td>

                            {{-- Price & Discount --}}
                            <td class="py-2 text-end">
                                <div class="input-group input-group-sm mb-1" style="max-width: 130px; margin-left: auto;">
                                    <span class="input-group-text py-0 px-2 text-muted">€</span>
                                    <input wire:model.live="sale_items.{{$itemKey}}.price" type="number" step="0.01" class="form-control form-control-sm text-end fw-semibold py-1" placeholder="0.00" title="{{ __('Unit Price') }}">
                                </div>
                                <div class="input-group input-group-sm" style="max-width: 130px; margin-left: auto;">
                                    <span class="input-group-text py-0 px-2 text-muted" style="font-size: 0.7rem;">-€</span>
                                    <input wire:model.live="sale_items.{{$itemKey}}.discount" type="number" step="0.01" class="form-control form-control-sm text-end text-danger py-1" placeholder="0.00" title="{{ __('Line Discount') }}">
                                </div>
                            </td>

                            {{-- Qty Stepper & Stock Info --}}
                            <td class="py-2 text-center">
                                <div class="d-inline-flex align-items-center gap-2">
                                    <div class="d-inline-flex align-items-center border rounded bg-white shadow-xs p-1">
                                        <button type="button" class="btn btn-sm btn-link text-secondary p-0 px-1" wire:click="decrementQuantity('{{ $itemKey }}')" title="{{ __('Decrease') }}">
                                            <i class="fa-solid fa-minus" style="font-size: 0.75rem;"></i>
                                        </button>
                                        <input wire:model.live="sale_items.{{$itemKey}}.quantity" type="number" min="1" class="form-control form-control-sm text-center fw-bold border-0 p-0 shadow-none" style="width: 42px;" placeholder="1">
                                        <button type="button" class="btn btn-sm btn-link text-secondary p-0 px-1" wire:click="incrementQuantity('{{ $itemKey }}')" title="{{ __('Increase') }}">
                                            <i class="fa-solid fa-plus" style="font-size: 0.75rem;"></i>
                                        </button>
                                    </div>
                                    @if ($availableStock !== null)
                                        @php
                                            $remainingStock = $availableStock - (int)($item['quantity'] ?? 1);
                                        @endphp
                                        <div class="text-nowrap" title="{{ __('Available stock in inventory: :total', ['total' => $availableStock]) }}">
                                            <span class="badge {{ $remainingStock <= 2 ? 'bg-danger text-white' : 'bg-light text-secondary border' }}" style="font-size: 0.68rem; font-weight: 600; padding: 4px 6px;">
                                                {{ $remainingStock }} {{ __('left') }}
                                            </span>
                                        </div>
                                    @endif
                                </div>
                            </td>

                            {{-- Total & Remove Action --}}
                            <td class="py-2 text-end">
                                <div class="d-flex align-items-center justify-content-end gap-2">
                                    <div class="text-end">
                                        <div class="fw-bold text-dark fs-6 font-monospace">€{{ number_format((float) ($item['total'] ?? 0), 2) }}</div>
                                        @if (!empty($item['discount']) && $item['discount'] > 0)
                                            <small class="text-success d-block" style="font-size: 0.7rem;">-€{{ number_format((float) $item['discount'], 2) }} {{ __('saved') }}</small>
                                        @endif
                                    </div>
                                    <button type="button" class="btn btn-sm btn-outline-danger border-0 p-1 ms-1" data-pos-remove-item="{{ $itemKey }}" aria-haspopup="dialog" title="{{ __('Remove item') }}">
                                        <i class="fas fa-trash-alt"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                        @empty
                        <tr>
                            <td colspan="6" class="text-center py-5">
                                <div class="text-muted">
                                    <i class="fa-solid fa-cart-shopping fa-3x mb-3 text-gray-300 d-block"></i>
                                    <span class="fw-bold fs-6 text-gray-700">{{ __('Cart is empty') }}</span>
                                    <p class="small text-muted mb-0 mt-1">{{ __('Scan barcode, enter SKU / serial number, or click + Custom Item to add products.') }}</p>
                                </div>
                            </td>
                        </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Checkout Bottom Area: Shown ONLY when items are added to the cart --}}
            @if (count($sale_items) > 0)
            <div class="row g-3 mt-2 pt-3 border-top">
                {{-- Payment Details Column --}}
                <div class="col-lg-6 col-12">
                    <div class="card border border-light-subtle bg-light p-3 rounded h-100 shadow-none">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="fw-bold mb-0 d-flex align-items-center text-dark">
                                <i class="fa-solid fa-credit-card me-2 text-primary"></i> {{ __('Payment Information') }}
                            </h6>
                            <div class="btn-group btn-group-sm" role="group">
                                <button type="button" wire:click="$set('is_split_payment', false)" class="btn {{ !$is_split_payment ? 'btn-primary text-white shadow-sm' : 'btn-outline-secondary bg-white' }} py-0 px-2 fw-semibold" style="font-size: 0.75rem;">
                                    {{ __('Single Method') }}
                                </button>
                                <button type="button" wire:click="toggleSplitPayment" class="btn {{ $is_split_payment ? 'btn-primary text-white shadow-sm' : 'btn-outline-secondary bg-white' }} py-0 px-2 fw-semibold" style="font-size: 0.75rem;">
                                    <i class="fa-solid fa-layer-group me-1"></i>{{ __('Split Payment') }}
                                </button>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="advance-reference" class="form-label small">{{ __('Customer Advance Reference') }}</label>
                            <div class="input-group input-group-sm">
                                <input id="advance-reference" wire:model="advanceReference" @readonly($advanceId) class="form-control" placeholder="DEP-000000">
                                @if ($advanceId)
                                    <button type="button" wire:click="removeAdvance" class="btn btn-outline-secondary">{{ __('Remove') }}</button>
                                @else
                                    <button type="button" wire:click="applyAdvance" class="btn btn-outline-primary" @disabled(!$customer_id)>{{ __('Apply Advance') }}</button>
                                @endif
                            </div>
                            @if ($advanceId)
                                <small class="text-success">{{ __('Advance applied') }} {{ $currencySymbol }}{{ number_format($advanceAmount / 100, 2) }}
                                    · {{ __('Amount to collect') }} {{ $currencySymbol }}{{ number_format(max(0, (float) $grand_total - $advanceAmount / 100), 2) }}</small>
                            @endif
                            @error('advanceReference') <div class="text-danger small">{{ $message }}</div> @enderror
                            @error('split_payments') <div class="text-danger small">{{ $message }}</div> @enderror
                            @error('sale_items') <div class="text-danger small">{{ $message }}</div> @enderror
                            @foreach ($errors->get('sale_items.*') as $messages)
                                @foreach ($messages as $message) <div class="text-danger small">{{ $message }}</div> @endforeach
                            @endforeach
                        </div>

                        @if ($advanceId && (float) $grand_total * 100 == $advanceAmount)
                            <p class="small text-success">{{ __('The advance covers this sale.') }}</p>
                        @elseif (!$is_split_payment)
                            <div class="mb-3">
                                <label class="small fw-bold mb-1">{{ __('Payment Method') }} <span class="text-danger">*</span></label>
                                <div class="btn-group w-100" role="group">
                                    <input type="radio" wire:model.live="payment_method" class="btn-check" name="btnradio" id="btnradio_cash" value="cash" autocomplete="off">
                                    <label class="btn {{ $payment_method === 'cash' ? 'btn-primary text-white shadow-sm' : 'btn-outline-secondary' }} fw-bold py-2" for="btnradio_cash">
                                        <i class="fa-solid fa-money-bill-wave me-1"></i> {{ __('Cash') }}
                                    </label>

                                    <input type="radio" wire:model.live="payment_method" class="btn-check" name="btnradio" id="btnradio_card" value="card" autocomplete="off">
                                    <label class="btn {{ $payment_method === 'card' ? 'btn-primary text-white shadow-sm' : 'btn-outline-secondary' }} fw-bold py-2" for="btnradio_card">
                                        <i class="fa-solid fa-credit-card me-1"></i> {{ __('Card') }}
                                    </label>

                                    <input type="radio" wire:model.live="payment_method" class="btn-check" name="btnradio" id="btnradio_bank" value="bank_transfer" autocomplete="off">
                                    <label class="btn {{ $payment_method === 'bank_transfer' ? 'btn-primary text-white shadow-sm' : 'btn-outline-secondary' }} fw-bold py-2" for="btnradio_bank">
                                        <i class="fa-solid fa-building-columns me-1"></i> {{ __('Bank Transfer') }}
                                    </label>

                                    <input type="radio" wire:model.live="payment_method" class="btn-check" name="btnradio" id="btnradio_other" value="other" autocomplete="off">
                                    <label class="btn {{ $payment_method === 'other' ? 'btn-primary text-white shadow-sm' : 'btn-outline-secondary' }} fw-bold py-2" for="btnradio_other">
                                        <i class="fa-solid fa-ellipsis me-1"></i> {{ __('Other') }}
                                    </label>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="small fw-bold mb-1">
                                    {{ $payment_method === 'other' ? __('Other payment details') : __('Payment Reference / Auth / Slip No.') }}
                                    <small class="text-muted fw-normal">({{ __('Optional') }})</small>
                                </label>
                                <input wire:model="payment_reference" type="text" class="form-control form-control-sm" placeholder="">
                            </div>
                        @else
                            {{-- Split Payment Inputs --}}
                            @php
                                $paidTotal = $this->getSplitPaidTotal();
                                $remaining = $this->getSplitRemainingAmount();
                                $isBalanced = $remaining == 0;
                            @endphp

                            {{-- Real-time Split Balance Bar --}}
                            <div class="alert {{ $isBalanced ? 'alert-success border-success' : ($remaining > 0 ? 'alert-warning border-warning' : 'alert-danger border-danger') }} py-2 px-3 mb-3 d-flex justify-content-between align-items-center">
                                <div>
                                    <span class="small fw-bold d-block">{{ __('Amount to collect') }}: {{ $currencySymbol }}{{ number_format(max(0, (float) $grand_total - $advanceAmount / 100), 2) }}</span>
                                    <span class="small text-muted">{{ __('Allocated') }}: <strong>{{ $currencySymbol }}{{ number_format($paidTotal, 2) }}</strong></span>
                                </div>
                                <div class="text-end">
                                    @if ($isBalanced)
                                        <span class="badge bg-success fs-7"><i class="fa-solid fa-check-circle me-1"></i>{{ __('Balanced') }}</span>
                                    @elseif ($remaining > 0)
                                        <span class="badge bg-warning text-dark fs-7"><i class="fa-solid fa-triangle-exclamation me-1"></i>{{ __('Remaining') }}: {{ $currencySymbol }}{{ number_format($remaining, 2) }}</span>
                                    @else
                                        <span class="badge bg-danger fs-7"><i class="fa-solid fa-circle-xmark me-1"></i>{{ __('Over by') }}: {{ $currencySymbol }}{{ number_format(abs($remaining), 2) }}</span>
                                    @endif
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="small fw-bold mb-1 text-secondary text-uppercase" style="font-size: 0.72rem; letter-spacing: 0.5px;">{{ __('Allocate Payments by Method') }} <span class="text-danger">*</span></label>
                                <div class="vstack gap-2">
                                    @foreach ($paymentMethods as $pm)
                                        @php
                                            $mCode = $pm->code;
                                            $mIcon = match($mCode) {
                                                'cash' => 'fa-money-bill-wave text-success',
                                                'card' => 'fa-credit-card text-info',
                                                'bank_transfer' => 'fa-building-columns text-primary',
                                                default => 'fa-ellipsis text-secondary',
                                            };
                                        @endphp
                                        <div class="bg-white border rounded p-2 shadow-none">
                                            <div class="d-flex justify-content-between align-items-center mb-1">
                                                <span class="small fw-bold text-dark">
                                                    <i class="fa-solid {{ $mIcon }} me-1"></i> {{ __($pm->name) }}
                                                </span>
                                                <button type="button" wire:click="fillRemainder('{{ $mCode }}')" class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size: 0.68rem;" title="{{ __('Auto-fill remaining balance into this method') }}">
                                                    {{ __('Fill Remainder') }}
                                                </button>
                                            </div>
                                            <div class="row g-1">
                                                <div class="col-6">
                                                    <div class="input-group input-group-sm">
                                                        <span class="input-group-text py-0 px-2 text-muted">{{ $currencySymbol }}</span>
                                                        <input type="number" step="0.01" min="0" wire:model.live.debounce.300ms="split_payments.{{ $mCode }}.amount" class="form-control form-control-sm text-end fw-bold" placeholder="0.00">
                                                    </div>
                                                </div>
                                                <div class="col-6">
                                                    <input type="text" wire:model="split_payments.{{ $mCode }}.reference" class="form-control form-control-sm" placeholder="{{ __('Ref / Note (opt)') }}" style="font-size: 0.75rem;">
                                                </div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @endif

                        <div class="mb-3">
                            <label class="small fw-bold mb-1">
                                {{ __('Payment Attachment (Slip / Receipt Photo)') }}
                                <small class="text-muted fw-normal">({{ __('Optional') }})</small>
                            </label>
                            <input wire:model="payment_attachment" type="file" accept="image/*,application/pdf" class="form-control form-control-sm">
                        </div>

                        {{-- Customer info --}}
                        <div class="row g-2 pt-2 border-top">
                            <div class="col-6">
                                <label class="small fw-bold mb-1">{{ __('Customer Name') }} <small class="text-muted">({{ __('Optional') }})</small></label>
                                <div class="position-relative">
                                    <input wire:model.live.debounce.250ms="customer_name" type="text" class="form-control form-control-sm" placeholder="{{ __('Walk In') }}">
                                    @if (collect($customers)->count())
                                    <div wire:key="customer_div" class="position-absolute rounded w-100 shadow mt-1 border overflow-scroll" style="background-color: rgb(243, 243, 243); max-height: 8rem; z-index: 1000;">
                                        <ul class="list-unstyled m-0 py-2 w-100">
                                            @foreach ($customers as $customer)
                                                <li wire:key="customer_li_{{$customer->id}}" class="px-3 w-100"><a wire:click="setCustomer('{{ $customer->id }}')" href="#" class="text-info"> {{ $customer->name }} {{ $customer->phone_no }} </a></li>
                                            @endforeach
                                        </ul>
                                    </div>
                                    @endif
                                </div>
                            </div>
                            <div class="col-6">
                                <label class="small fw-bold mb-1">{{ __('Phone Number') }} <small class="text-muted">({{ __('Optional') }})</small></label>
                                <input wire:model="customer_phone_no" type="text" class="form-control form-control-sm" placeholder="{{ __('Optional') }}">
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Totals Column --}}
                <div class="col-lg-6 col-12">
                    <div class="card border border-light-subtle bg-light p-3 rounded h-100 d-flex flex-column justify-content-between shadow-none">
                        <div>
                            <h6 class="fw-bold mb-3 d-flex align-items-center text-dark">
                                <i class="fa-solid fa-receipt me-2 text-primary"></i> {{ __('Order Summary') }}
                            </h6>
                            <table class="table table-sm table-borderless w-100 mb-3">
                                <tbody>
                                    <tr>
                                        <td class="text-start text-muted py-1">{{ __('Subtotal excl. tax') }}</td>
                                        <td class="text-end fw-bold py-1">{{ $currencySymbol }}{{ number_format((float)$subtotal, 2) }}</td>
                                    </tr>
                                    <tr>
                                        <td class="text-start text-muted py-1">{{ __('Discount applied') }}</td>
                                        <td class="text-end fw-bold text-danger py-1">- {{ $currencySymbol }}{{ number_format((float)$discount, 2) }}</td>
                                    </tr>
                                    <tr>
                                        <td class="text-start text-muted py-1">
                                            {{ $shop?->tax_label ?? 'TVA' }} <span class="small text-muted">({{ $shop?->gst_percent }}% {{ __('included in price') }})</span>
                                        </td>
                                        <td class="text-end fw-bold py-1">{{ $currencySymbol }}{{ number_format((float)$gst, 2) }}</td>
                                    </tr>
                                    <tr class="border-top">
                                        <td class="text-start fw-bold fs-5 py-2 text-dark">{{ __('Grand Total') }}</td>
                                        <td class="text-end fw-bold fs-4 py-2 text-primary">{{ $currencySymbol }}{{ number_format((float)$grand_total, 2) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="d-flex flex-column gap-2 pt-2">
                            @if ($needsPreviousDayClose)
                                <div class="alert alert-danger py-1 px-2 mb-0 small text-center">
                                    {{ __('Unclosed yesterday drawer detected. Close yesterday register first.') }}
                                </div>
                            @elseif ($needsTodayOpen)
                                <div class="alert alert-warning py-1 px-2 mb-0 small text-center">
                                    {{ __('Today\'s opening balance required before completing sale.') }}
                                </div>
                            @endif

                            <div class="d-flex gap-2">
                                <button wire:click="clearPos" type="button" class="btn btn-outline-danger py-2 px-3 fw-bold">
                                    <i class="fa-solid fa-trash-can me-1"></i> {{ __('Clear') }}
                                </button>
                                @if ($needsPreviousDayClose)
                                    <button wire:click="openClosePreviousDayModal" type="button" class="btn btn-danger flex-grow-1 py-2 fw-bold shadow-sm fs-6 d-flex align-items-center justify-content-center">
                                        <i class="fa-solid fa-lock me-2 fs-5"></i> {{ __('Close Yesterday\'s Register') }}
                                    </button>
                                @elseif ($needsTodayOpen)
                                    <button wire:click="openRegisterModal" type="button" class="btn btn-warning text-dark flex-grow-1 py-2 fw-bold shadow-sm fs-6 d-flex align-items-center justify-content-center">
                                        <i class="fa-solid fa-cash-register me-2 fs-5"></i> {{ __('Enter Opening Balance First') }}
                                    </button>
                                @else
                                    <button wire:click="sale" wire:loading.attr="disabled" wire:target="sale" type="button" class="btn btn-primary flex-grow-1 py-2 fw-bold shadow-sm fs-6 d-flex align-items-center justify-content-center">
                                        <i class="fa-solid fa-circle-check me-2 fs-5"></i> {{ __('Complete Sale (:sym:amt)', ['sym' => $currencySymbol, 'amt' => number_format((float)$grand_total, 2)]) }}
                                    </button>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            @endif
        </div>
    </div>

    <style>
        #pos_remove_item_dialog::backdrop {
            background-color: rgba(15, 23, 42, 0.65);
        }
        table tbody tr td {
            padding-left: 0.5rem !important;
            padding-right: 0.5rem !important;
        }
        table thead tr th {
            padding-left: 0.5rem !important;
            padding-right: 0.5rem !important;
        }
    </style>

    <script>
        document.addEventListener('livewire:initialized', function () {
            const barcodeInputId = 'pos_barcode_input';
            const posRoot = getBarcodeInput().closest('[wire\\:id]');
            const posId = posRoot.getAttribute('wire:id');
            const pos = Livewire.find(posId);
            const removeDialog = document.getElementById('pos_remove_item_dialog');
            const scanError = document.getElementById('pos_scan_error');
            let itemToRemove = null;
            let isSubmitting = false;
            let lastCharTime = 0;
            let charDeltas = [];
            let scannerTimer = null;

            function getBarcodeInput() {
                return document.getElementById(barcodeInputId);
            }

            function isModalOpen() {
                return removeDialog.open || !!document.querySelector('.modal.show, #livewire-error');
            }

            function isOtherInputFocused() {
                const active = document.activeElement;
                return active && active.id !== barcodeInputId && (
                    active.tagName === 'INPUT' || 
                    active.tagName === 'TEXTAREA' || 
                    active.tagName === 'SELECT' ||
                    active.isContentEditable
                );
            }

            function focusBarcodeField(selectText) {
                if (isModalOpen() || isOtherInputFocused()) return;

                const input = getBarcodeInput();
                if (input) {
                    if (document.activeElement !== input) {
                        input.focus();
                    }
                    if (selectText && input.value) {
                        input.select();
                    }
                }
            }

            function submitBarcode(val) {
                if (isSubmitting || isModalOpen() || !val) return;

                scanError.hidden = true;
                isSubmitting = true;
                if (scannerTimer) {
                    clearTimeout(scannerTimer);
                    scannerTimer = null;
                }
                charDeltas = [];

                pos.$call('add', val);
                getBarcodeInput().value = '';
            }

            removeDialog.querySelector('form').addEventListener('submit', function (event) {
                if (event.submitter?.value === 'remove') {
                    pos.$call('delete', itemToRemove);
                }
            });
            removeDialog.addEventListener('close', function () {
                itemToRemove = null;
                focusBarcodeField();
            });

            // 1. Initial focus
            setTimeout(focusBarcodeField, 120);

            // 2. Server-side focus event listener
            window.addEventListener('focus-barcode-input', function () {
                setTimeout(function () {
                    focusBarcodeField(true);
                }, 50);
            });

            Livewire.hook('commit', function ({ component, commit, succeed, fail }) {
                if (component.id !== posId || !commit.calls.some(call => call.method === 'add')) return;

                succeed(function () {
                    isSubmitting = false;
                });
                // Livewire does not settle the action promise when a request fails.
                fail(function () {
                    isSubmitting = false;
                    scanError.hidden = false;
                });
            });
            Livewire.hook('morphed', function ({ component }) {
                if (component.id === posId) {
                    setTimeout(focusBarcodeField, 60);
                }
            });

            document.addEventListener('click', function (e) {
                if (isModalOpen()) return;
                const removeButton = e.target.closest('[data-pos-remove-item]');
                if (removeButton) {
                    itemToRemove = removeButton.dataset.posRemoveItem;
                    removeDialog.showModal();
                    return;
                }
                const interactive = e.target.closest('a, button, input, select, textarea, label, [role="button"], .dropdown-menu');
                if (!interactive) {
                    setTimeout(focusBarcodeField, 60);
                }
            });

            // Keep scanner suffixes from moving focus or submitting a second time.
            document.addEventListener('keydown', function (e) {
                if (isModalOpen()) return;
                const barcodeInput = getBarcodeInput();
                if (!barcodeInput) return;

                // When user is typing inside the barcode input
                if (document.activeElement === barcodeInput) {
                    const now = Date.now();
                    if (lastCharTime) {
                        charDeltas.push(now - lastCharTime);
                        if (charDeltas.length > 12) charDeltas.shift();
                    }
                    lastCharTime = now;

                    // Intercept Enter (13) and Tab (9) so focus never jumps to sidebar brand logo
                    if (e.key === 'Enter' || e.keyCode === 13 || e.key === 'Tab' || e.keyCode === 9) {
                        e.preventDefault();
                        e.stopPropagation();
                        const val = barcodeInput.value.trim();
                        if (val) {
                            submitBarcode(val);
                        }
                        return false;
                    }

                    // Auto-detect fast hardware scanner output without Enter/Tab suffix
                    if (scannerTimer) clearTimeout(scannerTimer);
                    scannerTimer = setTimeout(function () {
                        const val = barcodeInput.value.trim();
                        const avg = charDeltas.length >= 3 
                            ? charDeltas.reduce((a, b) => a + b, 0) / charDeltas.length 
                            : 999;
                        if (avg < 55 && val.length >= 3) {
                            submitBarcode(val);
                        }
                        charDeltas = [];
                    }, 120);
                    return;
                }

                // Global scanner catch: if cashier scans while focus is not in any text input/modal
                if (isOtherInputFocused()) return;

                if (e.key === 'Enter' || e.keyCode === 13 || e.key === 'Tab' || e.keyCode === 9) {
                    const val = barcodeInput.value.trim();
                    if (val.length >= 2) {
                        e.preventDefault();
                        e.stopPropagation();
                        submitBarcode(val);
                    }
                    return;
                }

                if (e.key.length === 1 && !e.ctrlKey && !e.altKey && !e.metaKey) {
                    barcodeInput.focus();
                }
            }, true);
        });
    </script>
</div>
