<div>
    @include('includes.breadcrumb', ['data' => ['Stock' => route('stocks.index'), 'AddStock' => '']])

    @error('identifier') <div class="alert alert-danger">{{ $message }}</div> @enderror
    @foreach ($errors->get('variations.*') as $messages)
        @foreach ($messages as $message) <div class="alert alert-danger">{{ $message }}</div> @endforeach
    @endforeach
    <div wire:loading.flex wire:target="create">
        @include('includes.spinner')
    </div>

    @include('includes.alert')

    <div class="row mb-4">
        <div class="col-12">
            <div class="card border-0 shadow components-section">
                <div class="card-body">
                    <h1 class="h5 mb-4">{{ __('Find Product') }}</h1>

                    <form wire:submit.prevent="findProduct">
                        <div class="row">
                            <div class="col">
                                <div class="mb-4">
                                    <label>{{ __('Barcode / SKU / SerialNo*') }}</label>
                                    <input wire:model="identifier" type="text" class="form-control form-control-sm" autofocus required>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>


    @if (!empty($name))
    <div wire:key="add_to_stock_box" class="row">
        <div class="col-12 mb-4">
            <div class="card border-0 shadow components-section">

                <form wire:submit.prevent class="card-body">
                    <h1 class="h5 mb-4">{{ __('Add To Stock') }}</h1>

                    <div class="row">
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label for="brand">{{ __('Product Name*') }}</label>
                                <input wire:model="name" required type="text" class="form-control form-control-sm" readonly>
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label>{{ __('Category*') }}</label>
                                <select wire:model="category_id" required class="form-select readonly" readonly disabled>
                                    <option value="null" selected="selected" disabled>{{ __('Select Category') }}</option>
                                    @foreach ($categories as $category)
                                        <option value="{{ $category->id }}">{{ $category->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label>{{ __('Brand*') }}</label>
                                <select wire:model="brand_id" required class="form-select readonly" readonly disabled>
                                    <option value="null" selected="selected" disabled>{{ __('Select Brand') }}</option>
                                    @foreach ($brands as $brand)
                                        <option value="{{ $brand->id }}">{{ $brand->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                    @if ($has_variations)
                        <div class="alert alert-info d-flex align-items-center mb-4">
                            <i class="fa-solid fa-boxes-stacked me-2"></i>
                            <div><strong>{{ __('Bulk variation receiving') }}</strong><br><small>{{ __('Enter quantities for all variations receiving stock. Leave unused rows at zero.') }}</small></div>
                        </div>
                        <div class="table-responsive rounded border border-info-subtle mb-4">
                            <table class="table table-sm align-middle mb-0">
                                <thead class="table-light"><tr><th>{{ __('Variation') }}</th><th>{{ __('Supplier') }}</th><th>{{ __('Current stock') }}</th><th>{{ __('Sale price') }}</th><th>{{ __('Purchase price') }}</th><th>{{ __('Receive quantity') }}</th></tr></thead>
                                <tbody>
                                    @foreach ($variations as $index => $variation)
                                        <tr wire:key="bulk_variation_{{ $variation['id'] }}">
                                            <td class="fw-semibold">{{ $variation['variation_name'] }}</td>
                                            <td>
                                                <select wire:model="variations.{{ $index }}.supplier_id" class="form-select form-select-sm" style="min-width:130px">
                                                    <option value="">{{ __('Default / None') }}</option>
                                                    @foreach ($suppliers as $sup)
                                                        <option value="{{ $sup->id }}">{{ $sup->name }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td>{{ $variation['quantity'] }}</td>
                                            <td>{{ number_format($variation['price'], 2) }}</td>
                                            <td placeholder="0"><input wire:model="variations.{{ $index }}.add_purchase_price" type="number" min="0" step="0.01" class="form-control form-control-sm" style="min-width:110px"></td>
                                            <td placeholder="0"><input wire:model="variations.{{ $index }}.add_quantity" type="number" min="0" class="form-control form-control-sm fw-bold" style="min-width:110px"></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @error('variations') <small class="text-danger d-block mb-3">{{ $message }}</small> @enderror
                    @endif
                    <div class="row">
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label>{{ __('SKU/Barcode*') }}</label>
                                <input wire:model="sku" type="text" class="form-control form-control-sm" required readonly>
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label for="brand">{{ __('Model No.') }}</label>
                                <input wire:model="model_no" type="text" class="form-control form-control-sm" readonly>
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label>{{ __('SN/IMEI') }}</label>
                                <input wire:model="serial_no" type="text" class="form-control form-control-sm" readonly>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row rounded py-2 mb-4" style="background-color: rgb(228, 228, 228); margin-left:0.01rem;margin-right:0.01rem;">
                        <label class="pb-1">{{ __('Previous Attributes:') }}</label>
                        @foreach ($productAttributesOld as $k => $productAttribute)
                            <div wire:key="key_old_{{ $k }}" class="row px-0 mx-0">
                                <div class="col-12 col-md-6">
                                    <div class="mb-1">
                                        <label class="small">{{ __('Key') }}</label>
                                        <input readonly wire:model="productAttributesOld.{{$loop->index}}.name" type="text" class="form-control small form-control-sm">
                                    </div>
                                </div>
                                <div class="col-12 col-md-6">
                                    <div class="mb-1">
                                        <label class="small">{{ __('Value') }}</label>
                                        <input readonly wire:model="productAttributesOld.{{$loop->index}}.values" type="text" class="form-control small form-control-sm">
                                    </div>
                                </div>
                            </div>            
                        @endforeach
                    </div>

                    <div class="row rounded py-2 mb-4" style="background-color: rgb(228, 228, 228); margin-left:0.01rem;margin-right:0.01rem;">
                        <div class="d-flex justify-content-between">
                            <label class="pb-1">{{ __('Add New Attributes:') }}</label>
                            <button type="button" wire:click="addAttributeField" class="btn btn-white btn-sm m-0" type="button"><i class="fa-solid fa-plus"></i> Add Attribute</button>
                        </div>
                        @foreach ($productAttributes as $k => $productAttribute)
                            <div wire:key="key_{{ $k }}" class="row px-0 mx-0">
                                <div class="col-12 col-md-6">
                                    <div class="mb-1">
                                        <label class="small">{{ __('Key') }}</label>
                                        <input wire:model.live="productAttributes.{{$loop->index}}.name" type="text" class="form-control small form-control-sm" placeholder="Ex: Color">
                                    </div>
                                </div>
                                <div class="col-12 col-md-6">
                                    <div class="mb-1">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <label class="small">{{ __('Value') }}</label>
                                            @if ($k != 0)
                                                <i wire:click="deleteAttributeField('{{ $k }}')" role="button" class="fa-solid fa-trash text-danger"></i>
                                            @endif
                                        </div>
                                        <input wire:model.live="productAttributes.{{$loop->index}}.values" type="text" class="form-control small form-control-sm" placeholder="Ex: Green,Blue,White">
                                    </div>
                                </div>
                            </div>            
                        @endforeach
                    </div>
                    <div class="row">
                        <div class="col-12 col-md-3">
                            <div class="mb-3">
                                <label for="purchase-paid">{{ __('Amount Paid') }}</label>
                                <input id="purchase-paid" wire:model="paid_amount" type="number" step="0.01" min="0" class="form-control form-control-sm">
                                @error('paid_amount') <span class="text-danger small">{{ $message }}</span> @enderror
                            </div>
                        </div>
                        <div class="col-12 col-md-3">
                            <div class="mb-4">
                                <label>{{ __('Payment Method') }}</label>
                                <select wire:model="payment_method_id" class="form-select form-select-sm">
                                    <option value="">{{ __('Select Payment Method') }}</option>
                                    @foreach($paymentMethods as $method)
                                        <option value="{{ $method->id }}">{{ $method->name }}</option>
                                    @endforeach
                                </select>
                                @error('payment_method_id') <span class="text-danger small">{{ $message }}</span> @enderror
                            </div>
                        </div>
                        <div class="col-12 col-md-3">
                            <div class="mb-4">
                                <label for="brand">{{ $has_variations ? __('Default Purchase Price') : __('New Purchase Price*') }} @if($has_variations)<small class="text-muted">({{ __('set per variation above') }})</small>@endif</label>
                                <input wire:model="purchase_price" type="text" class="form-control form-control-sm" {{ $has_variations ? 'readonly' : '' }}>
                            </div>
                        </div>
                        <div class="col-12 col-md-3">
                            <div class="mb-4">
                                <label>{{ $has_variations ? __('Default Sale Price') : __('Sale Price*') }}</label> <small class="text-muted small">({{ $has_variations ? __('set per variation') : __('Price Per Unit') }})</small>
                                <input wire:model="price" required type="text" class="form-control form-control-sm" readonly>
                            </div>
                        </div>
                        <div class="col-12 col-md-3">
                            <div class="mb-4">
                                <label>{{ $has_variations ? __('Total quantity received (calculated)') : __('New Purchase Quantity*') }} | <small>{{ $has_variations ? __('Use the variation table above') : __('Current Qty: ' . $current_quantity) }}</small></label>
                                <input wire:model="quantity" required type="number" class="form-control form-control-sm" {{ $has_variations ? 'readonly' : '' }} placeholder="0">
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label>{{ __('Purchase Date') }}</label>
                                <input wire:model="purchase_date" type="date" class="form-control form-control-sm">
                            </div>
                        </div>

                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label>{{ __('Supplier') }}</label>
                                <select wire:model="supplier_id" class="form-select">
                                    <option value="null" selected="selected" disabled>{{ __('Select Supplier') }}</option>
                                    @foreach ($suppliers as $supplier)
                                        <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label>{{ __('Warranty') }}</label>
                                <select wire:model="warranty_id" class="form-select" disabled readonly>
                                    <option value="null" selected="selected" disabled>{{ __('Select Warranty') }}</option>
                                    @foreach ($warranties as $warranty)
                                        <option value="{{ $warranty->id }}">{{ $warranty->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label>{{ __('Description') }}</label>
                                <textarea wire:model="description" rows="1" class="form-control form-control-sm" readonly></textarea>
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label>{{ __('Remark') }}</label>
                                <textarea wire:model="remark" rows="1" class="form-control form-control-sm" readonly></textarea>
                            </div>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="mb-4">
                                <label>{{ __('Status') }}</label>
                                <select wire:model="status" class="form-select" disabled readonly>
                                    <option value="1">{{ __('Active') }}</option>
                                    <option value="0">{{ __('Inactive') }}</option>
                                </select>
                            </div>
                        </div>
                    </div>

                    <div>
                        <button type="button" wire:click="create" class="btn btn-primary btn-sm">{{ __('Add To Stock') }}</button>
                    </div>
                </form>

            </div>
        </div>
    </div>
    @endif

</div>
