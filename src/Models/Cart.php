<?php

declare(strict_types=1);

namespace Vanilo\Cart\Models;

use Illuminate\Support\Facades\App;
use App\Models\Admin\Prescription;
use Vanilo\Cart\Contracts\Cart as CartContract;
use Vanilo\Contracts\Buyable;
use Carbon\Carbon;
use Vanilo\Cart\Models\CartItemProxy;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Konekt\Enum\Eloquent\CastsEnums;
use Vanilo\Cart\Exceptions\InvalidCartConfigurationException;
use Vanilo\Adjustments\Contracts\Adjustable;
use Vanilo\Adjustments\Models\AdjustmentTypeProxy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Vanilo\Cart\Traits\CheckoutFunctions;
use App\Classes\Utilities;
use App\Models\Admin\Lists;
use App\Models\Admin\ShipmentMethod;
use App\Models\Admin\ZoneGroup;
use App\Modulos\Plural\PluralProvider;
use App\Rules\CartGiftsValidForCheckout;
use App\Rules\CartItemsStockValidForCheckout;
use App\Rules\CartItemsValidForCheckout;
use Vanilo\Cart\Helpers\Modifier;
use Vanilo\Cart\Traits\HasModifiers;
use Vanilo\Product\Models\ProductProxy;
use Vanilo\Product\Models\ProductStateProxy;
use App\Classes\CustomerCardService;

class Cart extends Model implements CartContract, Adjustable
{
	use CastsEnums;
	use HasModifiers;
	use CheckoutFunctions;

	public $validator;

	public const EXTRA_PRODUCT_MERGE_ATTRIBUTES_CONFIG_KEY = 'vanilo.cart.extra_product_attributes';

	protected $guarded = ['id'];

	protected $enums = [
		'state' => 'CartStateProxy@enumClass'
	];

	public static function boot()
	{
		parent::boot();

		static::retrieved(function ($model) {
			$model->cartInit();
		});

		static::deleting(function ($model) {
			#$model->removeAllAdjustments();
			$model->clear();
		});
	}

	public function cartInit(bool $override_state = false)
	{
		$itemsWereUnfolded = false;

		if ($this->state->isRequiresUpdate()) {
			$this->resetState();
			$this->buildCartGlobals();
			$this->unfoldCartItemsForDiscounts();
			$this->load('items');
			$itemsWereUnfolded = true;
		}

		foreach ($this->items as &$item) {
			$item->cartItemInit();
		}

		$this->buildCartGlobals();

		if (!$itemsWereUnfolded && $this->hasScalableDiscountItemsWithoutLevel()) {
			$this->unfoldCartItemsForDiscounts();
			$this->load('items');

			foreach ($this->items as &$item) {
				$item->cartItemInit();
			}

			$this->buildCartGlobals();
		}

		$this->updateAdjustments();
	}

	public function setLoadingState()
	{
		if ($this->state->isAbandoned()) {
			return;
		}

		$this->state = CartStateProxy::LOADING();
		$this->save();
	}

	public function setRequiresUpdateState()
	{
		if ($this->state->isRequiresUpdate()) {
			return;
		}

		$this->state = CartStateProxy::REQUIRES_UPDATE();
		$this->save();
	}

	public function resetState()
	{
		$this->state = CartStateProxy::ACTIVE();
		$this->save();
	}

	/**
	 * @return \Illuminate\Database\Eloquent\Relations\HasMany
	 */
	public function items()
	{
		$model = $this->hasMany(CartItemProxy::modelClass(), 'cart_id', 'id')->where('product_type', 'product')->listableInverse();

		return $model;
	}

	public function prescriptionItem()
	{
		$model = $this->hasMany(CartItemProxy::modelClass(), 'cart_id', 'id')->where('product_type', 'prescription');

		return $model;
	}

	/**
	 * @inheritDoc
	 */
	public function getItems(): Collection
	{
		if ($this->hasPrescription()) {
			return $this->items->merge($this->prescriptionItem);
		} else {
			return $this->items;
		}
	}

	/**
	 * Marosca para clonar items de oferta
	 */
	public function getItemsDisplay(): Collection
	{
		/* $this->load('items');

		foreach ($this->items as &$item) {
			$item->cartItemInit();
		} */

		#debug($this->items);

		#dd($this, $this->items);

		$items = [
			'cart' => clone $this->items,
			'free' => []
		];

		$out = $this->outOfStockItems();

		foreach ($items['cart'] as &$item) {
			$item->prices = $item->formattedPrice(); # refreshes the price attribute
			$item->display_quantity = $item->quantity();

			if (isset($item->properties) && property_exists($item->properties, 'fake') && $item->properties->fake) {
				$item->can_change_quantity = false;
			} else {
				$item->can_change_quantity = true;
			}

			$isOut = $out->where('product_id', $item->product_id)->first();
			if (null !== $isOut) {
				if ($isOut->out_of_stock) {
					$item->out_of_stock = true;
					$item->missing_units = false;
				} else if ($isOut->missing_units) {
					$item_to_update = $this->items->where('product_id', $item->product_id)->first();
					if (null !== $item_to_update) {
						$update_result = $this->setItemQty($item_to_update, 9999999999);
						$item = $update_result->item;
						$item->prices = $item->formattedPrice();
						$item->display_quantity = $item->quantity();
					}

					$item->out_of_stock = false;
					$item->missing_units = true;
				} else {
					$item->out_of_stock = false;
					$item->missing_units = false;
				}
			}

			foreach ($item->adjustments()->getIterator() as $adjustment) {
				if (AdjustmentTypeProxy::IsVisualSeparator($adjustment->type)) {
					if ($adjustment->type == AdjustmentTypeProxy::OFERTA_BARATO() || $adjustment->type == AdjustmentTypeProxy::OFERTA_PROD_IGUAL()) {
						$free_item = clone $item;

						$free_quantity = $adjustment->getData('quantity');
						$free_item->display_quantity = $free_quantity;

						if ($adjustment->type == AdjustmentTypeProxy::OFERTA_BARATO()) {
							$item->display_quantity = $item->quantity - $free_quantity;
							$item->free_quantity = $free_quantity;
						}

						if ($adjustment->type == AdjustmentTypeProxy::OFERTA_BARATO()) {
							if ($free_quantity != $item->quantity) {
								array_push($items['free'], $free_item);
							}
						} else {
							array_push($items['free'], $free_item);
						}
					} else if ($adjustment->type == AdjustmentTypeProxy::OFERTA_PROD()) {
						/* $free_item = clone $item;
						# Esta assim porque se formos buscar o produto direto nao temos model do cartitem e da erro a carregar o produto.
						$free_item->setRelation('product', Product::where('sku', $adjustment->getData('sku'))->get()->first()); */

						$gifts = ProductProxy::withoutEvents(function () use ($adjustment) {
							return ProductProxy::whereIn('id', $adjustment->getData('possible_gifts'))->hasStock()->get();
						});

						$item->adjustment_identifier 	= $adjustment->getUniqueIdentifier(); # added for the gift selection to work properly, otherwise if there are multiple gifts for different adjustments they override the session variable
						$item->nr_possible_gifts     	= $adjustment->getData('nr_possible_gifts');
						$item->possible_gifts         	= $gifts;
						$item->selected_gifts         	= $adjustment->getData('selected_gifts'); # $gifts->whereIn('id', $adjustment->getData('selected_gifts'));
					}
				}
			}
		}

		$items['free'] = collect($items['free']);

		return collect($items);
	}

	public function checkAvailability(Buyable $product, $item, $qty)
	{
		# 1 se o produto tem stock - adiciona
		# 1.1 se tiver stock suficiente para adicionar adiciona tudo
		# 1.2 senao adiciona apenas o que tiver e envia um aviso a dizer quantas unidades adicionou

		# 2 nao tem stock
		# 2.1 mas tem disponibilidade limitada adiciona ao carrinho até ao valor maximo permitido desse produto
		# 2.2 tem stock ilimitado adiciona ao carrinho até ao valor maximo permitido desse produto
		# 2.3 nao adiciona nao tem stock

		$errors = [];
		$itemQuantity = 0;

		if (isset($item)) {
			$itemQuantity = $item->quantity;
		}

		if (!$product->isUnlimitedAvailability() && !$product->isLimitedAvailability()) {
			if (Cache::get('settings.products.add_unlimited_quantity_to_cart') == 0) {
				if ((null !== $item && ($qty > $itemQuantity && $itemQuantity + $qty > $product->getStock())) || ($qty > $product->getStock() || $itemQuantity + $qty > $product->getStock())) {
					$qty = $product->getStock();
					$errors[] = (object) ['type' => 'warning', 'message' => 'not-enough-stock'];
				}
			}
		}
		if (isset($product->max_stock_cart) && $product->max_stock_cart > 0) {
			if (null !== $item && $itemQuantity + $qty > $product->max_stock_cart) {
				$qty = $itemQuantity + $qty; //abs($product->max_stock_cart - $itemQuantity);
				$errors[] = (object) ['type' => 'warning', 'message' => 'max-quantity-reached'];
			} else if (null === $item && $qty > $product->max_stock_cart) {
				$qty = $product->max_stock_cart;
				$errors[] = (object) ['type' => 'warning', 'message' => 'max-quantity-reached'];
			}
		}

		if (session()->has('list_code')) {
			$list = Lists::where('code', session()->get('list_code'))->first();

			$productQtd = $list->linkable->products()
				->wherePivot('product_id', $product->id)
				->first()->pivot->quantity;

			$purchasedQuantity = $list->orders()
				->whereHas('items', function ($query) use ($product) {
					$query->where('product_id', $product->id);
				})->with('items')
				->get()
				->flatMap(function ($order) {
					return $order->items;
				})
				->where('product_id', $product->id)
				->sum('quantity');

			$productQtd = $list->calculateAvailableQuantity($product->id);

			if (isset($productQtd) && $productQtd > 0) {
				if (null !== $item && $itemQuantity + $qty > $productQtd) {
					$qty = $productQtd;
					$errors[] = (object) ['type' => 'warning', 'message' => 'max-quantity-reached'];
				} else if (null === $item && $qty > $productQtd) {
					$qty = $productQtd;
					$errors[] = (object) ['type' => 'warning', 'message' => 'max-quantity-reached'];
				}
			}
		}

		return (object) [
			'errors'    => collect($errors),
			'quantity'     => $qty
		];
	}

	/**
	 * @inheritDoc
	 */
	public function addItem(Buyable $product, $qty = 1, $params = [])
	{
		if (!$product->isCustomProduct()) {
			$item = $this->items()->ofCart($this)->byProduct($product)->first();
			$qt = $qty;

			$result = $this->checkAvailability($product, $item, $qt);
			$qt = $result->quantity;

			if (!$product->isLens() && $item) {
				if (count($result->errors) > 0) {
					$item->quantity = $qt;
				} else {
					$item->quantity += $qt;
				}


				if (isset($product->max_stock_cart) && $product->max_stock_cart > 0 && $item->quantity > $product->max_stock_cart) {
					$item->quantity = $product->max_stock_cart;
				}

				$item->save();
			} else {
				$item = $this->items()->create(
					array_merge(
						$this->getDefaultCartItemAttributes($product, $qt),
						$this->getExtraProductMergeAttributes($product),
						$params['attributes'] ?? []
					)
				);
			}

			$this->setRequiresUpdateState();

			return (object) [
				'errors'    => $result->errors,
				'item'         => $item
			];
		}
	}

	public function addPrescription(Prescription $prescription)
	{
		$item = $this->prescriptionItem()->ofCart($this)->first();

		if ($item) {
			if ($item->product_id != $prescription->id) {
				Prescription::find($item->product_id)->delete();
			}

			$item->product_id = $prescription->id;
			$item->save();
		} else {
			$item = $this->items()->create([
				'product_type' => 'prescription',
				'product_id' => $prescription->id,
				'quantity' => 1,
				'price_vat' => 0
			]);
		}

		return $item;
	}

	public function hasPrescription(): bool
	{
		return $this->prescriptionItem->count() > 0 ? true : false;
	}

	/**
	 * @inheritDoc
	 */
	public function setItemQty($item, $qty = 1)
	{
		# remover estes campos vindos do getDisplayItems, quando a quantidade é forçada devido a falta de stock
		$item->offsetUnset('missing_units');
		$item->offsetUnset('out_of_stock');
		$item->offsetUnset('display_quantity');
		$item->offsetUnset('missing_units');
		$item->offsetUnset('out_of_stock');
		$item->offsetUnset('display_quantity');
		$item->offsetUnset('nr_possible_gifts');
		$item->offsetUnset('possible_gifts');
		$item->offsetUnset('selected_gifts');
		$item->offsetUnset('free_quantity');
		$item->offsetUnset('can_change_quantity');
		$item->offsetUnset('prices');


		$qt = $qty;

		if ($qt > $item->quantity) {
			$result = $this->checkAvailability($item->product, $item, $qt - $item->quantity);
			$qt = $result->quantity;

			if (count($result->errors) > 0) {
				$item->quantity = $qt;
			} else {
				$item->quantity += $qt;
			}
		} else {
			$item->quantity = $qt;
		}

		if ($item) {
			if ($qt > 0) {
				if (isset($item->product->max_stock_cart) && $item->product->max_stock_cart > 0 && $item->quantity > $item->product->max_stock_cart) {
					$item->quantity = $item->product->max_stock_cart;
				}

				$item->save();
			} else {
				$this->removeItem($item);
			}
		}

		$this->setRequiresUpdateState();

		return (object) [
			'errors'    => $result->errors ?? collect(),
			'item'         => $item
		];
	}

	/**
	 * @inheritDoc
	 */
	public function removeItem($item)
	{
		if ($item) {
			$item->delete();
		}

		$this->setRequiresUpdateState();
	}

	/**
	 * @inheritDoc
	 */
	public function removeProduct(Buyable $product)
	{
		$items = $this->items()->ofCart($this)->byProduct($product)->get();

		foreach ($items as $item) {
			$this->removeItem($item);
		}

		$this->setRequiresUpdateState();
	}

	/**
	 * @inheritDoc
	 */
	public function clear()
	{
		# os items tem de ser removidos 1 a 1 caso contrario nao elimina os adjustments dos items
		foreach ($this->items as $item) {
			$item->delete();
		}

		# funçao original (nao elimina os adjustments dos items)
		#$this->items()->ofCart($this)->delete();

		$this->setRequiresUpdateState();
	}

	public function buildCartGlobals()
	{
		$this->discounts = $this->getProductDiscounts();
		$this->applyableDiscounts = $this->getApplyableDiscounts();
		$this->conflictingDiscounts = $this->getConflictingDiscounts();
	}

	public function totalAccumulatedCard(): array
	{
		$acumulatedValue = 0;
		$balance_available_dates = [];
		$string_dates = [];
		foreach ($this->items as &$item) {
			$item->cartItemInit();
		}

		if (Cache::get('settings.client_card') == 1) {
			if ($this->getItems() !== null && count($this->getItems()) > 0) {
				$customerCardService = new CustomerCardService();
				$items = $this->getItems()->map(function ($item) {
					$itemArray = $item->toArray();

					if ($item->product_type == "prescription") {
						$itemArray['price'] = 0;
						$itemArray['original_price'] = 0;
					} else {
						$itemArray['price'] = $item->prices->price_unit;
						$itemArray['original_price'] = $item->prices->original_price_unit;
					}
					$itemArray['is_promo'] = $item->adjustments()->hasPromo();
					$itemArray['vat'] = $item->product->VAT_rate ?? 23;
					$itemArray['date'] = Carbon::now()->toDateTimeString();
					// get all category ids for the product
					if (!empty($item->product->category_data) && $item->product->category_data->count() > 0) {
						$itemArray['categories_id'] = $item->product->category_data->pluck('category_id')->map('intval')->toArray();
					} else {
						$itemArray['categories_id'] = [];
					}
					return $itemArray;
				})->toArray();

				$cardCampaignPoints = $customerCardService->calculate('online', $items, true, $this->id);
				$balance_available_dates = $cardCampaignPoints['balance_available_dates'] ?? [];
				$acumulatedValue = (float) $cardCampaignPoints['points'];
			}
		}

		return ['points' => $acumulatedValue, 'balance_available_dates' => $balance_available_dates];
	}

	public function totalAccumulatedCompany(): array
	{
		$accumulatedValue = 0;
		$percentage = 0;
		$eligibleSubtotal = 0;

		if ($this->hasPrescription()) {
			return [
				'points' => $accumulatedValue,
				'percentage' => $percentage,
				'eligible_subtotal' => $eligibleSubtotal,
			];
		}

		$user = $this->user;
		$company = $user?->company;

		if (!$user || !$company || !$company->is_active) {
			return [
				'points' => $accumulatedValue,
				'percentage' => $percentage,
				'eligible_subtotal' => $eligibleSubtotal,
			];
		}

		$eligibleSubtotal = (float) $this->itemsTotal();
		$percentage = (float) ($company->points_percentage ?? 0);

		if ($percentage > 0 && $eligibleSubtotal > 0) {
			$accumulatedValue = round($eligibleSubtotal * ($percentage / 100), 2);
		}

		return [
			'points' => $accumulatedValue,
			'percentage' => $percentage,
			'eligible_subtotal' => $eligibleSubtotal,
		];
	}

	public function totalWithCard(): float
	{
		return $this->itemsTotal() + $this->adjustments()->total();
	}

	public function weight(?ShipmentMethod $shipmentMethod = null, ?ZoneGroup $zoneGroup = null): float
	{
		return (float) $this->items->sum(function ($item) use ($shipmentMethod, $zoneGroup) {
			return (float) $item->weight($shipmentMethod, $zoneGroup);
		});
	}

	/**
	 * The cart's user relationship
	 *
	 * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
	 */
	public function user()
	{
		$userModel = config('vanilo.cart.user.model') ?: config('auth.providers.users.model');

		return $this->belongsTo($userModel);
	}

	/**
	 * @inheritDoc
	 */
	public function getUser()
	{
		return $this->user;
	}

	/**
	 * @inheritDoc
	 */
	public function setUser($user)
	{
		if ($user instanceof Authenticatable) {
			$user = $user->id;
		}

		$this->user_id = $user;
	}

	public function scopeActives($query)
	{
		return $query->whereIn('state', CartState::getActiveStates());
	}

	public function scopeOfUser($query, $user)
	{
		return $query->where('user_id', is_object($user) ? $user->id : $user);
	}

	/**
	 * Returns the default attributes of a Buyable for a cart item
	 *
	 * @param Buyable $product
	 * @param integer $qty
	 *
	 * @return array
	 */
	protected function getDefaultCartItemAttributes(Buyable $product, $qty)
	{
		return [
			'product_type'     => $product->morphTypeName(),
			'product_id'     => $product->getId(),
			'quantity'         => $qty,
			'price_vat'     => $product->getPriceVat()
		];
	}

	/**
	 * Returns the extra product merge attributes for cart_items based on the config
	 *
	 * @param Buyable $product
	 *
	 * @throws InvalidCartConfigurationException
	 *
	 * @return array
	 */
	protected function getExtraProductMergeAttributes(Buyable $product)
	{
		$result = [];
		$cfg = config(self::EXTRA_PRODUCT_MERGE_ATTRIBUTES_CONFIG_KEY, []);

		if (!is_array($cfg)) {
			throw new InvalidCartConfigurationException(
				sprintf(
					'The value of `%s` configuration must be an array',
					self::EXTRA_PRODUCT_MERGE_ATTRIBUTES_CONFIG_KEY
				)
			);
		}

		foreach ($cfg as $attribute) {
			if (!is_string($attribute)) {
				throw new InvalidCartConfigurationException(
					sprintf(
						'The configuration `%s` can only contain an array of strings, `%s` given',
						self::EXTRA_PRODUCT_MERGE_ATTRIBUTES_CONFIG_KEY,
						gettype($attribute)
					)
				);
			}

			$result[$attribute] = $product->{$attribute};
		}

		return $result;
	}

	public static function Abandonded(?int $since = 5, ?string $type = 'MINUTE', ?bool $grouped = false, ?string $orderby = 'ASC')
	{
		/* $query->select(DB::raw("DATE(created_at) AS created_at"), DB::raw('COUNT(*) AS count'))
			->where('state', CartStateProxy::ABANDONDED()->value())
			->whereBetween('created_at', [DB::raw("DATE_ADD(NOW(), INTERVAL -$since $type)"), DB::raw('NOW()')]);

		if ($grouped) {
			$query->orderBy('created_at', $orderby)
				->groupBy(DB::raw('DATE(created_at)'));
		} */

		$query = DB::table('carts')
			->select(DB::raw("DATE(created_at) AS created_at"), DB::raw('COUNT(*) AS count'))
			->where('state', CartStateProxy::ABANDONDED()->value())
			->whereBetween('created_at', [DB::raw("DATE_ADD(NOW(), INTERVAL -$since $type)"), DB::raw('NOW()')]);

		if ($grouped) {
			$query->orderBy('created_at', $orderby)
				->groupBy(DB::raw('DATE(created_at)'));
		}

		return $query;
	}

	public function scopeAbandondedWithinDates(Builder $query, $start, ?string $end = null, ?bool $grouped = false, ?string $orderby = 'ASC')
	{
		if (!isset($end)) {
			$end = Carbon::now()->addDay();
		} else {
			$end = Carbon::parse($end)->addDay();
		}

		$query->select(DB::raw("DATE(created_at) AS since"), DB::raw('COUNT(*) AS count'))
			->where('state', CartStateProxy::ABANDONDED()->value())
			->whereBetween('created_at', [DB::raw("DATE('$start')"), DB::raw("'$end'")]);

		if ($grouped) {
			$query->orderBy('created_at', $orderby)
				->groupBy(DB::raw('DATE(created_at)'));
		}

		return $query;
	}

	public function scopeAbandondedToday(Builder $query, ?string $orderby = 'ASC')
	{
		return $query->select(DB::raw('DATE(created_at) AS created_at'), DB::raw('COUNT(*) AS count'))
			->where('state', CartStateProxy::ABANDONDED()->value())
			->where(DB::raw('WEEK(DATE(created_at))'), DB::raw('WEEK(NOW())'))
			->where(DB::raw('DAY(DATE(created_at))'), DB::raw('DAY(NOW())'))
			->orderBy(DB::raw('DATE(created_at)'), $orderby)
			->groupBy(DB::raw('DATE(created_at)'));
	}

	public function scopeAbandondedThisWeek(Builder $query, ?string $orderby = 'ASC')
	{
		return $query->select(DB::raw('DATE(created_at) AS created_at'), DB::raw('COUNT(*) AS count'))
			->where('state', CartStateProxy::ABANDONDED()->value())
			->where(DB::raw('WEEK(DATE(created_at))'), DB::raw('WEEK(NOW())'))
			->orderBy(DB::raw('DATE(created_at)'), $orderby)
			->groupBy(DB::raw('DATE(created_at)'));
	}

	public function scopeAbandondedThisMonth(Builder $query, ?string $orderby = 'ASC')
	{
		return $query->select(DB::raw('DATE(created_at) AS created_at'), DB::raw('COUNT(*) AS count'))
			->where('state', CartStateProxy::ABANDONDED()->value())
			->where(DB::raw('MONTH(DATE(created_at))'), DB::raw('MONTH(NOW())'))
			->where(DB::raw('YEAR(DATE(created_at))'), DB::raw('YEAR(NOW())'))
			->orderBy(DB::raw('DATE(created_at)'), $orderby)
			->groupBy(DB::raw('DATE(created_at)'));
	}

	public function scopeAbandondedThisYear(Builder $query, ?string $orderby = 'ASC')
	{
		return $query->select(DB::raw('DATE(created_at) AS created_at'), DB::raw('COUNT(*) AS count'))
			->where('state', CartStateProxy::ABANDONDED()->value())
			->where(DB::raw('YEAR(DATE(created_at))'), DB::raw('YEAR(NOW())'))
			->orderBy(DB::raw('DATE(created_at)'), $orderby)
			->groupBy(DB::raw('DATE(created_at)'));
	}

	public function outOfStockItems()
	{
		$out = collect();
		$mode = config('plural.stock_check_mode', 'plural');
		$usePlural = config('plural.active', false)
			&& $mode !== 'site'
			&& (request()->routeIs('checkout.summary') || request()->routeIs('checkout.finish'));
		$pluralItems = collect();
		$siteItems = $this->items;

		if ($usePlural) {
			if ($mode === 'mixed') {
				[$pluralItems, $siteItems] = $this->items->partition(fn ($item) => $item->product->plural !== null);
			} else {
				$pluralItems = $this->items;
				$siteItems = collect();
			}
		}

		if ($pluralItems->isNotEmpty()) {
			$plural = App::make(PluralProvider::class);

			$stocks = $plural->verifyStocks($pluralItems->pluck('product'));
			foreach ($stocks as $key => $stock) {
				$item = $pluralItems->where('product.plural.matnr', $key)->first();
				if (null !== $item) {
					if ($stock <= 0) {
						$item->out_of_stock = true;
						$out->add($item);
					} else if ($stock < $item->quantity) {
						$item->missing_units = true;
						$out->add($item);
					}
				}
			}
		}

		if ($siteItems->isNotEmpty()) {
			if (session()->has('list_code')) {
				$list = Lists::where('code', session()->get('list_code'))->first();
			}
			foreach ($siteItems as $item) {
				if (!$item->product->isOnStock()) {
					$item->out_of_stock = true;
					$out->add($item);
				} else if (!$item->product->hasSuficientStock($item->quantity)) {
					$item->missing_units = true;
					$out->add($item);
				}

				if (session()->has('list_code')) {

					// Obtém a quantidade disponível do produto
					$productAvailableQuantity = $list->calculateAvailableQuantity($item->product_id);

					// Verifica se a quantidade do item excede a disponível
					if ($item->quantity > $productAvailableQuantity) {
						if ($productAvailableQuantity == 0) {
							$item->out_of_stock = true;
							$out->add($item);
						} else {
							$item->missing_units = true;
							$out->add($item);
						}
					}
				}
			}
		}

		return $out;
	}

	public function validator()
	{
		return isset($this->validator) ? $this->validator : null;
	}

	public function isValid()
	{
		$this->validator = Validator::make(['items' => 1, 'stock' => 1, 'gifts' => 1], [
			'items'    => [new CartItemsValidForCheckout($this)],
			'stock'    => [new CartItemsStockValidForCheckout($this)],
			'gifts'    => [new CartGiftsValidForCheckout($this)]
		], [], []);

		return !$this->validator->fails();
	}
}
