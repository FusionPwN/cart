<?php

namespace Vanilo\Cart\Traits;

use App\Models\Admin\Card;
use App\Models\Admin\Coupon;
use App\Models\Admin\CouponType;
use App\Models\Admin\Order;
use App\Models\Admin\ShipmentMethod;
use App\Rules\Coupon\CanBeUsedInZone;
use App\Rules\Coupon\CanBeUsedWithDiscounts;
use App\Rules\Coupon\CanBeUsedWithProducts;
use App\Rules\Coupon\CanBeUsedWithMedicines;
use App\Rules\Coupon\HasUsesLeft;
use App\Rules\Coupon\IsCouponActive;
use App\Rules\Coupon\IsCouponExpired;
use App\Rules\Coupon\IsStartDateValid;
use App\Rules\Coupon\IsUserAllowed;
use App\Rules\Coupon\IsValidShippingAdjustment;
use App\Rules\Coupon\OrderHasMinValue;
use App\Rules\Coupon\ProductsAllowFreeShipping;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Konekt\Address\Models\Country;
use Vanilo\Adjustments\Adjusters\ClientCard;
use Vanilo\Adjustments\Adjusters\DiscountFree;
use Vanilo\Adjustments\Adjusters\DiscountLeastExpensiveFree;
use Vanilo\Adjustments\Adjusters\DiscountPercNum;
use Vanilo\Adjustments\Adjusters\DiscountSameFree;
use Vanilo\Adjustments\Adjusters\DiscountScalablePercNum;
use Vanilo\Adjustments\Adjusters\SimpleShippingFee;
use Vanilo\Adjustments\Contracts\AdjustmentType;
use Vanilo\Adjustments\Models\Adjustment;
use Vanilo\Adjustments\Models\AdjustmentTypeProxy;
use Illuminate\Support\Str;
use Vanilo\Adjustments\Adjusters\CouponFreeShipping;
use Vanilo\Adjustments\Adjusters\CouponPerc;
use Vanilo\Adjustments\Adjusters\CouponNum;
use Vanilo\Cart\Models\CartCoupons;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Vanilo\Adjustments\Adjusters\FeePackagingBag;
use Vanilo\Cart\Models\Cart;
use App\Models\Admin\PostalCodeWhitelist;
use App\Models\Admin\ZoneGroup;
use Vanilo\Adjustments\Adjusters\CouponFreebieOffer;
use Vanilo\Adjustments\Adjusters\CouponFreeProduct;
use Vanilo\Adjustments\Adjusters\SimplePaymentFee;
use Vanilo\Cart\Helpers\Modifier;
use Vanilo\Payment\Models\PaymentMethod;
use Vanilo\Product\Models\ProductProxy;

trait CheckoutFunctions
{
	public array $discounts = [];
	public array $applyableDiscounts = [];
	public array $conflictingDiscounts = [];

	public $couponValidator;
	public $activeCoupon;
	public $shippingAddress;
	public $shippingBag;
	public $shippingBagValue;


	public $validationErrors = [];

	public ShipmentMethod $shipping;
	public ZoneGroup $shippingZone;
	public Country $selectedCountry;
	public Card $card;
	public PaymentMethod $payment;

	public function coupons()
	{
		if ($this instanceof Cart) {
			return $this->belongsToMany(Coupon::class, 'cart_coupons')->using(CartCoupons::class);
		} else if ($this instanceof Order) {
			return $this->belongsToMany(Coupon::class, 'orders_coupons');
		}

		throw new Exception(
			sprintf(
				'Class must be an instance of %s or %s, %s given',
				Cart::class,
				Order::class,
				$this::class
			)
		);
	}

	/**
	 * Returns a specific item from cart
	 * 
	 * @param $id (product id)
	 * 
	 */
	public function getItem(string|int $value, ?string $field = 'id')
	{
		return $this->items->where("product.$field", $value)->first();
	}

	/**
	 * Checks if item exists in cart
	 * 
	 * @param $id (product id)
	 * 
	 * @return bool
	 */
	public function hasItem(string|int $value, ?string $field = 'id'): bool
	{
		return (bool) count($this->items->where("product.$field", $value)) > 0;
	}

	/**
	 * Checks if items exists in cart
	 * 
	 * @param $ids (product id)
	 * 
	 * @return bool
	 */
	public function hasItems(array $ids, ?string $field = 'id'): bool
	{
		foreach ($ids as $id) {
			if ($this->hasItem($id, $field)) {
				return true;
			}
		}

		return false;
	}

	public function getProductDiscounts()
	{
		$discounts = [];

		foreach ($this->items as $item) {
			$product = $item->product;
			$p_discounts = $product->validDiscountTree;

			if (isset($p_discounts)) {
				foreach ($p_discounts as $p_discount) {
					if (isset($discounts[$p_discount->id])) {
						array_push($discounts[$p_discount->id]['cart_items'], $item);
					} else {
						$discounts[$p_discount->id]['discount_data'] = $p_discount;
						$discounts[$p_discount->id]['cart_items'] = array();
						array_push($discounts[$p_discount->id]['cart_items'], $item);
					}

					break; # NAO PERMITIR QUE MAIS DO QUE UMA CAMPANHA SEJA APLICADA AO PRODUTO
				}
			}
		}

		return $discounts;
	}

	public function getApplyableDiscounts()
	{
		$applyableDiscounts = [];

		foreach ($this->discounts as &$discount) {
			$discount_data = $discount['discount_data'];
			$cart_items = collect($discount['cart_items']);
			$discount['cart_items'] = $cart_items;

			$discount_tag = $discount_data->get_tipo_nome->tag;
			$discount['tag'] = $discount_tag;

			if ($discount_data->isApplyable($cart_items)) {
				switch ($discount_tag) {
					case 'desconto_perc_euro':
						break;
					case 'oferta_barato':
						$discount['cart_items'] = $discount['cart_items']->sortBy('prices.price_unit');
						break;
					case 'oferta_prod_igual':
						break;
					case 'oferta_prod':
						break;
					case 'oferta_percentagem':
						$discount['cart_items'] = $discount['cart_items']->sortByDesc('prices.price_unit')->values(); # values()->all() para fazer reset nas keys do array
						break;
					case 'oferta_desc_carrinho':
						break;
				}

				$applyableDiscounts[$discount_data->id] = $discount;
			}
		}

		return $applyableDiscounts;
	}

	public function getConflictingDiscounts()
	{
		$conflictingDiscounts = [];

		foreach ($this->applyableDiscounts as $discount) {
			$discount_data = $discount['discount_data'];
			foreach ($this->applyableDiscounts as $discout_comparisson) {
				$discount_comparisson_data = $discout_comparisson['discount_data'];
				if ($discount_data->id == $discount_comparisson_data->id) {
					continue;
				} else {
					foreach ($discount['cart_items'] as $item) {
						foreach ($discout_comparisson['cart_items'] as $item_comparisson) {
							if ($item->product->id == $item_comparisson->product->id) {
								$conflictingDiscounts[$discount_data->id] = $discount_data;
							}
						}
					}
				}
			}
		}

		return $conflictingDiscounts;
	}

	public function unfoldCartItemsForDiscounts()
	{
		foreach ($this->applyableDiscounts as $discount) {
			$discount_data = $discount['discount_data'];
			$item_count = $discount['cart_items']->sum('quantity');
			$discount_items = $discount['cart_items'];

			if ($this instanceof Order) {
				$discount_items = $discount_items->reject(function ($item) {
					return $item->overridesPrice();
				});
			}

			if ($discount['tag'] == 'oferta_percentagem') {
				$level_count = 0;
				$level_list = [];

				$level_list = $this->buildScalablePercentageLevelList($discount_data, $item_count);

				$level_list = collect($level_list)->sortBy('value')->values()->all();
				$level_list_count = 0;

				foreach ($discount_items as $item) {
					if ($discount['tag'] == 'oferta_percentagem') {
						for ($i = 0; $i < $item->quantity; $i++) {
							$level_list[$level_list_count]['product_id'] = $item->product_id;

							$level_list_count++;
						}
					}
				}

				$level_list = collect($level_list)
					->filter(function ($item) {
						return array_key_exists('product_id', $item);
					})
					->values();

				$unfolded_lines = $level_list
					->groupBy('level') // Group by 'level'
					->flatMap(function ($items, $level) {
						return $items->groupBy('product_id') // Group by 'product_id'
							->map(function ($productItems, $product_id) use ($level) {
								return [
									'product_id' => $product_id,
									'quantity' => $productItems->count(), // Count occurrences of each product_id
									'level' => $level,
								];
							});
					})
					->values();

				$treated = [];
				foreach ($unfolded_lines as $line) {
					$fake = false;

					if (!in_array($line['product_id'], $treated)) {
						$treated[] = $line['product_id'];

						$items = $this->items->where('product_id', $line['product_id']);
						if ($this instanceof Order) {
							$items = $items->reject(function ($item) {
								return $item->overridesPrice();
							});
						}

						$item = $items->first();
						if (null === $item) {
							continue;
						}

						$unfolded_count = $unfolded_lines->where('product_id', $line['product_id'])->count();

						if ($unfolded_count > 1) {
							for ($i = 0; $i < $unfolded_count; $i++) {
								$l = $unfolded_lines->where('product_id', $line['product_id'])->values()[$i];

								$new_item = $item->replicate();
								$new_item->relations = [];
								$new_item->quantity = $l['quantity'];
								$new_item->properties = [
									'discount_id' 		=> $discount_data->id,
									'discount_name' 	=> $discount_data->name,
									'discount_level' 	=> $l['level'],
									'old_item_id' 		=> $item->id,
									'fake'				=> $fake,
								];

								$new_item->push();
								$fake = true;
							}
						} else {
							$new_item = $item->replicate();
							$new_item->relations = [];
							$new_item->quantity = $line['quantity'];
							$new_item->properties = [
								'discount_id' 		=> $discount_data->id,
								'discount_name' 	=> $discount_data->name,
								'discount_level' 	=> $line['level'],
								'old_item_id' 		=> $item->id,
								'fake'				=> false,
							];

							$new_item->push();
						}

						foreach ($items as $item) {
							$item->delete();
						}
					}
				}
			}
		}
	}

	public function hasScalableDiscountItemsWithoutLevel(): bool
	{
		foreach ($this->applyableDiscounts as $discount) {
			if ($discount['tag'] != 'oferta_percentagem') {
				continue;
			}

			foreach ($discount['cart_items'] as $item) {
				if (null === data_get($item->properties, 'discount_level')) {
					return true;
				}
			}
		}

		return false;
	}

	private function buildScalablePercentageLevelList(object $discount_data, int $item_count): array
	{
		$levels = $discount_data->properties->levels ?? [];
		$variant = $discount_data->properties->variant ?? 'variant-a';
		$level_count = 0;
		$level_list = [];

		if (empty($levels) || $item_count <= 0) {
			return $level_list;
		}

		if ($variant == 'variant-a') {
			for ($i = 0; $i < $item_count; $i++) {
				$level_count = $level_count > count($levels) - 1 ? 0 : $level_count;
				$level_list[] = [
					'level' => $level_count,
					'value' => $levels[$level_count]
				];

				$level_count++;
			}

			return $level_list;
		}

		if ($variant == 'variant-b') {
			$max_level = min($item_count, count($levels)) - 1;

			for ($i = 0; $i < $item_count; $i++) {
				$level_list[] = [
					'level' => $max_level,
					'value' => $levels[$max_level]
				];
			}

			return $level_list;
		}

		if ($variant == 'variant-c') {
			$max_level = min($item_count, count($levels)) - 1;

			for ($i = 0; $i < $item_count - 1; $i++) {
				$level_list[] = [
					'level' => -1,
					'value' => 0
				];
			}

			$level_list[] = [
				'level' => $max_level,
				'value' => $levels[$max_level]
			];

			return $level_list;
		}

		if ($variant == 'variant-d') {
			$max_level = min($item_count, count($levels)) - 1;
			$repeat_count = intdiv($item_count, count($levels));

			for ($x = 0; $x < $item_count - $repeat_count; $x++) {
				$level_list[] = [
					'level' => -1,
					'value' => 0
				];
			}

			for ($i = 0; $i < $repeat_count; $i++) {
				$level_list[] = [
					'level' => $max_level,
					'value' => $levels[$max_level]
				];
			}

			$remainder = $item_count % count($levels);

			for ($z = 0; $z < $remainder; $z++) {
				$max_level = $remainder - 1;
				$level_list[$item_count - 1 - $repeat_count] = [
					'level' => $max_level,
					'value' => $levels[$max_level]
				];
			}

			return $level_list;
		}

		if ($variant == 'variant-e') {
			if ($item_count === 1) {
				return [[
					'level' => 0,
					'value' => $levels[0]
				]];
			}

			$pair_quantity = $item_count % 2 === 0 ? $item_count : $item_count - 1;
			$pair_level = min($pair_quantity, count($levels)) - 1;

			if ($item_count % 2 !== 0) {
				$level_list[] = [
					'level' => 0,
					'value' => $levels[0]
				];
			}

			for ($i = count($level_list); $i < $item_count; $i++) {
				$level_list[] = [
					'level' => $pair_level,
					'value' => $levels[$pair_level]
				];
			}

			return $level_list;
		}

		return $this->buildScalablePercentageLevelList((object) [
			'properties' => (object) [
				'variant' => 'variant-a',
				'levels' => $levels,
			],
		], $item_count);
	}

	public function updateAdjustments()
	{
		foreach ($this->items as $item) {
			if ($this instanceof Order && $item->overridesPrice()) {
				#keep empty
			} else {
				if ($item->product->isSimpleProduct()) {
					$item->updateIntervalAdjustments($this);
					$item->updateDirectDiscountAdjustments($this);
				}

				if ($item->product->isBundleProduct()) {
					$item->updateBundleDiscountAdjustments($this);
				}
			}
		}

		foreach ($this->applyableDiscounts as $discount) {
			$discount_data = $discount['discount_data'];
			$item_count = $discount['cart_items']->sum(fn($item) => $item->quantity());
			$items_total_value = $discount['cart_items']->sum('total');

			if ($discount['tag'] == 'oferta_barato' || $discount['tag'] == 'oferta_prod') {
				if ($discount_data->offer_type == 'quantity') {
					$remainder = $item_count % $discount_data->purchase_number;
					$free_quantity = intdiv($item_count - $remainder, $discount_data->purchase_number) * $discount_data->offer_number;
				} else if ($discount_data->offer_type == 'amount') {
					$remainder = fmod($items_total_value, $discount_data->purchase_amount);
					$free_quantity = floor(($items_total_value - $remainder) / $discount_data->purchase_amount) * $discount_data->offer_number;
				} else {
					$remainder = 0;
					$free_quantity = 0;
				}

                $sessionKey = 'checkout.' . $discount['tag'] . '-' . $discount_data->id . '.selected_gifts';
                $gifts = session($sessionKey, []);
                $temp_gifts = [];
                if (count($gifts) > $free_quantity) {
                    for ($i = 0; $i < $free_quantity; $i++) {
                        $temp_gifts["selection-$i"] = $gifts["selection-$i"];
                    }

                    session()->put($sessionKey, $temp_gifts);
                } else if (count($gifts) < $free_quantity) {
                    $this->validationErrors[] = 'missing_gift_selection';
                }
			}

			foreach ($discount['cart_items'] as $item) {
				if (($this instanceof Order && $item->overridesPrice()) || !$item->product->isSimpleProduct()) {
				} else {
					if ($item->product->validDirectDiscount() && !$item->product->directDiscountStacksWithDiscounts() && $discount_data['can_stack_direct_discount'] == 1) {
						continue;
					}

					if ($discount['tag'] == 'desconto_perc_euro') {
						$item->adjustments()->create(new DiscountPercNum($this, $item, $discount_data));
					} else if ($discount['tag'] == 'oferta_barato') {
						$offer_quantity = $free_quantity > $item->quantity ? $item->quantity : $free_quantity;

						if ($free_quantity > 0) {
							$item->adjustments()->create(new DiscountLeastExpensiveFree($this, $item, $discount_data, $offer_quantity));
						}

						$free_quantity -= $offer_quantity;
					} else if ($discount['tag'] == 'oferta_prod_igual') {
						$item->adjustments()->create(new DiscountSameFree($this, $item, $discount_data));
					} else if ($discount['tag'] == 'oferta_prod') {
						$item->adjustments()->create(new DiscountFree($this, $discount_data, $free_quantity));
						break; # break pq este desconto só vai ser aplicado 1x
					} else if ($discount['tag'] == 'oferta_percentagem') {
						$discountLevel = data_get($item->properties, 'discount_level');
						if (null === $discountLevel) {
							continue;
						}

						$item->adjustments()->create(new DiscountScalablePercNum($this, $item, $discount_data, $discountLevel, $item->quantity));
					}
				}
			}
		}

		foreach ($this->items as $item) {
			if ($this instanceof Order && $item->overridesPrice()) {
			} else {
				if ($item->product->isSimpleProduct()) {
					$item->updateStoreDiscountAdjustments($this);
				}
			}
		}

		$this->refreshCouponAdjustments();
		if (null !== $this->id) {
			$this->updateFeePackagingBag();
		}
		#$this->updatePaymentFee();
		$this->updateClientCard();

		if ($this instanceof Cart && !$this->state->isAbandoned()) {
			$this->resetState();
		}
	}
	protected function refreshCouponAdjustments()
	{
		if ($this->coupons->first()) {
			$email = null;

			if ($this instanceof Order) {
				$email = $this->email;
			}

			$this->validateCoupon($this->coupons->first(), $email);

			if ($this->couponValidator->fails()) {
				$this->activeCoupon = null;
				$this->removeCoupon();
			} else {
				$this->activeCoupon = $this->coupons->first();
				$this->updateCouponAdjustments($this->coupons->first());
			}
		}
	}
	public function itemsPreventFreeShipping($withItems = false)
	{
		$retval = $withItems ? [] : false;

		foreach ($this->items as $item) {
			if ($item->preventsFreeShipping()) {
				if ($withItems) {
					array_push($retval, $item);
				} else {
					$retval = true;
					break;
				}
			}
		}

		return $retval;
	}

	public function itemsTotal(): float
	{
		return $this->items->sum('total');
	}

	public function vatTotal(): float
	{
		return $this->itemsVatTotal();
	}

	public function itemsVatTotal(): float
	{
		return $this->items->sum(function ($item) {
			return $item->vatTotal();
		});
	}

	public function removeAdjustment(?Modifier $adjustment, ?AdjustmentType $type = null)
	{
		if (isset($type)) {
			$type = Str::upper($type->value());

			$adjustment = $this->adjustments()->byType(AdjustmentTypeProxy::$type())->first();

			if (isset($adjustment)) {
				$this->removeAdjustment($adjustment);
			}
		} else {
			$this->adjustments()->remove($adjustment);
		}
	}

	public function removeAllAdjustments($removeFromItems = false)
	{
		$this->adjustments()->relation()->delete();

		if ($removeFromItems) {
			foreach ($this->items as $item) {
				$item->removeAllAdjustments();
			}
		}
	}

	public function setShipping(ShipmentMethod $shipping)
	{
		$this->shipping = $shipping;
	}

	public function setPayment(PaymentMethod $payment)
	{
		$this->payment = $payment;
	}

	public function setCard(Card $card)
	{
		$this->card = $card;
	}

	public function setCountry(Country $country)
	{
		$this->selectedCountry = $country;
	}

	public function setShippingAddress($shippingAddress)
	{
		$this->shippingAddress = $shippingAddress;
	}

	public function setShippingBag($shippingBag)
	{
		$this->shippingBag = $shippingBag;
	}

	public function setShippingBagValue($shippingBagValue)
	{
		$this->shippingBagValue = $shippingBagValue;
	}

	public function getAdjustmentByType(AdjustmentType $type = null)
	{
		if (!isset($type)) {
			throw new Exception(
				sprintf(
					'Adjustment type is empty. Please provide a valid value.',
					''
				)
			);
		}
		return $this->adjustments()->byType($type)->first();
	}

	public function updateShippingFee()
	{
		if (!isset($this->shipping) || !isset($this->selectedCountry)) {
			return false;
		}

		$price = $this->shipping->price ?? 0;
		$threshold = null;
		$cause = null;

		if ($this->shipping->usesWeight()) {
			$this->shippingZone = $this->shipping->whereHasZonesAndCountry($this->selectedCountry)->first()->zones->first();

			if (!isset($this->shippingZone) || !isset($this->shippingZone->pivot)) {
				throw new Exception('Shipping method uses weights but no zone was found');
			}

			$shippingWeights = $this->shipping
				->weightIntervalThatFitsCart($this)
				->get();

			foreach ($shippingWeights as $shippingWeight) {
				if ($shippingWeight->zone_group_id == $this->shippingZone->id) {
					$price = $shippingWeight->price;
				}
			}

			if (!isset($shippingWeights) && count($shippingWeights) == 0) {
				throw new Exception('Shipping method uses weights but no weight was found');
			}

			if ((!isset($this->shippingZone->pivot->max_weight) || $this->shippingZone->pivot->max_weight == 0 || $this->weight($this->shipping, $this->shippingZone) < $this->shippingZone->pivot->max_weight) && !$this->itemsPreventFreeShipping() && $this->itemsTotal() >= $this->shippingZone->pivot->min_value && $this->shippingZone->pivot->shipping_offer == 1) {
				$threshold = $this->shippingZone->pivot->min_value ?? null;
				$cause = 'order_value';
			} else {
				if (isset($this->shippingZone->pivot->max_weight_optional) || isset($this->shippingZone->pivot->min_value_optional)) {
					if ((!isset($this->shippingZone->pivot->max_weight_optional) || $this->shippingZone->pivot->max_weight_optional == 0 || $this->weight($this->shipping, $this->shippingZone) < $this->shippingZone->pivot->max_weight_optional) && !$this->itemsPreventFreeShipping() && $this->itemsTotal() >= $this->shippingZone->pivot->min_value_optional && $this->shippingZone->pivot->shipping_offer == 1) {
						$threshold = $this->shippingZone->pivot->min_value_optional ?? null;
						$cause = 'order_value';
					} else {
						if ($this->allItemsHaveFreeShipping($this->shipping, $this->shippingZone)) {
							$threshold = 0;
							$cause = 'items';
						}
					}
				} else {
					if ($this->allItemsHaveFreeShipping($this->shipping, $this->shippingZone)) {
						$threshold = 0;
						$cause = 'items';
					}
				}
			}
		} else if ($this->shipping->isDirectDelivery() || $this->shipping->isHomeDelivery()) {
			if ($this->shipping->isDirectDelivery()) {
				if (!$this instanceof Order && !$this->isWithinDirectDeliverySchedule($this->shipping)) {
					throw new Exception('Entrega direta indisponível neste horário');
				}
				// Para entrega direta, mantém o preço do método, não usa o preço do código postal
				// Mas valida se existe código postal válido
				$havePriceInPostalCode = PostalCodeWhitelist::where('postalcode', $this->shippingAddress['postalcode'])->get();
				if (count($havePriceInPostalCode) == 0) {
					$postalCodeArr = explode('-', $this->shippingAddress['postalcode']);
					$havePriceInPostalCode = PostalCodeWhitelist::where('postalcode', $postalCodeArr[0])->get();
					if (count($havePriceInPostalCode) == 0) {
						throw new Exception('Este código postal não é valido para entrega ao domicilio');
					}
				}
				// Se for oferta, zera o preço
				if (!$this->itemsPreventFreeShipping() && $havePriceInPostalCode->first()->shipping_offer == 1) {
					$threshold = $havePriceInPostalCode->first()->value ?? null;
					$cause = 'order_value';
					$this->shipping->price = 0;
					$price = 0;
				} else {
					$this->shipping->price = $this->shipping->price ?? 0;
					$price = $this->shipping->price;
				}
				// Se usar distância, calcula o preço pela distância
				if ($this->shipping->use_distance_pricing == 1) {
					$geoService = app(\App\Services\GeolocationService::class);
					$shippingAddressForGeo = is_array($this->shippingAddress)
						? $this->shippingAddress
						: (method_exists($this->shippingAddress, 'toArray') ? $this->shippingAddress->toArray() : (array) $this->shippingAddress);
					$distance = $geoService->distanceFromPharmacy($shippingAddressForGeo);
					if (!$distance) {
						throw new Exception('Não foi possível calcular a distância');
					}
					$rule = $this->shipping->distances
						->sortBy('min_km')
						->first(function ($item) use ($distance) {
							return $item->min_km <= $distance &&
								(is_null($item->max_km) || $item->max_km >= $distance);
						});
					if (!$rule) {
						throw new Exception('Entrega não disponível para esta distância');
					}
					$this->shipping->price = $rule->price;
					$price = $rule->price;
				}
			} else {
				// Home delivery (não entrega direta) mantém lógica anterior
				$havePriceInPostalCode = PostalCodeWhitelist::where('postalcode', $this->shippingAddress['postalcode'])->get();
				if (count($havePriceInPostalCode) > 0) {
					if (!$this->itemsPreventFreeShipping() && $havePriceInPostalCode->first()->shipping_offer == 1) {
						$threshold = $havePriceInPostalCode->first()->value ?? null;
						$cause = 'order_value';
					}
					if ($this->shipping->use_distance_pricing == 1) {
						$geoService = app(\App\Services\GeolocationService::class);
						$shippingAddressForGeo = is_array($this->shippingAddress)
							? $this->shippingAddress
							: (method_exists($this->shippingAddress, 'toArray') ? $this->shippingAddress->toArray() : (array) $this->shippingAddress);
						$distance = $geoService->distanceFromPharmacy($shippingAddressForGeo);
						if (!$distance) {
							throw new Exception('Não foi possível calcular a distância');
						}
						$rule = $this->shipping->distances
							->sortBy('min_km')
							->first(function ($item) use ($distance) {
								return $item->min_km <= $distance &&
									(is_null($item->max_km) || $item->max_km >= $distance);
							});
						if (!$rule) {
							throw new Exception('Entrega não disponível para esta distância');
						}
						$price = $rule->price;
					} else {
						$price = $havePriceInPostalCode->first()->shipping_price;
					}
				} else {
					$postalCodeArr = explode('-', $this->shippingAddress['postalcode']);
					$havePriceInPostalCode = PostalCodeWhitelist::where('postalcode', $postalCodeArr[0])->get();
					if (count($havePriceInPostalCode) == 0) {
						throw new Exception('Este código postal não é valido para entrega ao domicilio');
					} else if (count($havePriceInPostalCode) == 1) {
						if (!$this->itemsPreventFreeShipping() && $havePriceInPostalCode->first()->shipping_offer == 1) {
							$threshold = $havePriceInPostalCode->first()->value ?? null;
							$cause = 'order_value';
						}
						$price = $havePriceInPostalCode->first()->shipping_price;
					} else if (count($havePriceInPostalCode) > 1) {
						$priceT = $havePriceInPostalCode->first()->shipping_price;
						$count = 0;
						foreach ($havePriceInPostalCode as $item) {
							if ($item->shipping_price != $priceT) {
								$count = 1;
							}
						}
						if ($count == 0) {
							if (!$this->itemsPreventFreeShipping() && $havePriceInPostalCode->first()->shipping_offer == 1) {
								$threshold = $havePriceInPostalCode->first()->value ?? null;
								$cause = 'order_value';
							}
							$price = $priceT;
						} else {
							$curl = curl_init();
							curl_setopt_array($curl, array(
								CURLOPT_RETURNTRANSFER => 1,
								CURLOPT_URL => config('coolsis.codpostal.url') . '/?codpostal1=' . $postalCodeArr[0] . '&codpostal2=' . $postalCodeArr[1],
							));
							$resp = curl_exec($curl);
							if ($resp) {
								$json_array = (array) json_decode($resp);
								$ret['localidade'] = $json_array[0]->localidade;
								$ret['nome_concelho'] =  $json_array[0]->nome_concelho;
								$ret['nome_distrito'] =  $json_array[0]->nome_distrito;
								$havePriceInPostalCode = PostalCodeWhitelist::where('postalcode', $postalCodeArr[0])->whereRaw('LOWER(parish) = ?', [strtolower($json_array[0]->localidade)])->first();
								if (isset($havePriceInPostalCode)) {
									if (!$this->itemsPreventFreeShipping() && $havePriceInPostalCode->shipping_offer == 1) {
										$threshold = $havePriceInPostalCode->value ?? null;
										$cause = 'order_value';
									}
									$price = $havePriceInPostalCode->shipping_price;
								}
							} else {
								throw new Exception('Este código postal não é valido para entrega ao domicilio');
							}
							curl_close($curl);
						}
					}
					if ($this->shipping->use_distance_pricing == 1) {
						$geoService = app(\App\Services\GeolocationService::class);
						$shippingAddressForGeo = is_array($this->shippingAddress)
							? $this->shippingAddress
							: (method_exists($this->shippingAddress, 'toArray') ? $this->shippingAddress->toArray() : (array) $this->shippingAddress);
						$distance = $geoService->distanceFromPharmacy($shippingAddressForGeo);
						if (!$distance) {
							throw new Exception('Não foi possível calcular a distância');
						}
						$rule = $this->shipping->distances
							->sortBy('min_km')
							->first(function ($item) use ($distance) {
								return $item->min_km <= $distance &&
									(is_null($item->max_km) || $item->max_km >= $distance);
							});
						if (!$rule) {
							throw new Exception('Entrega não disponível para esta distância');
						}
						$price = $rule->price;
					}
				}
			}
		} else if ($this->shipping->isStorePickup()) {
			// Verifica se tem definido o limite para oferta
			if (isset($this->shipping->free_shipping_over) && $this->shipping->free_shipping_over > 0) {
				$threshold = (float) $this->shipping->free_shipping_over;
				// Se o total da encomenda >= limite -> oferta
				if (!$this->itemsPreventFreeShipping() && $this->total() >= $this->shipping->free_shipping_over) {
					$this->shipping->price = 0;
					$price = 0;
				} else {
					$this->shipping->price = $this->shipping->price ?? 0;
				}
			} else {
				// Se não tiver limite configurado ou estiver a 0, cobra sempre o preço base
				$this->shipping->price = $this->shipping->price ?? 0;
			}
		}

		if (config('coolsis.ssgnr.active') && $this->shipping->usesWeight()) {

			if ($this->itemsTotal() >= 0 && $this->itemsTotal() < 20) {
				$taxa = 2.00;
			} elseif ($this->itemsTotal() >= 20 && $this->itemsTotal() < 30) {
				$taxa = 1.50;
			} else {
				$taxa = 0.00;
			}

			$this->shipping->price = $this->shipping->price + $taxa;
			$price = $price + $taxa;
		}

		$shippingAdjustment = $this->adjustments()->create(new SimpleShippingFee($this->shipping, $price, $threshold, $cause));
		if ($this->coupons->first()?->type == CouponType::FREESHIPPING()) {
			$this->refreshCouponAdjustments();
		}
		return $shippingAdjustment;
	}

	protected function isWithinDirectDeliverySchedule(ShipmentMethod $method): bool
	{
		$now = now();
		$today = $now->format('d-m');

		$blockedDays = collect(explode(',', (string) ($method->direct_delivery_blocked_days ?? '')))
			->map(fn($day) => trim($day))
			->filter();

		if ($blockedDays->contains($today)) {
			return false;
		}

		$schedule = (string) ($method->direct_delivery_schedule ?? '');

		$specialDaysScheduleRaw = $method->direct_delivery_special_days_schedule ?? null;
		if (is_string($specialDaysScheduleRaw) && $specialDaysScheduleRaw !== '') {
			$specialDaysSchedule = json_decode($specialDaysScheduleRaw, true);
			if (json_last_error() === JSON_ERROR_NONE && is_array($specialDaysSchedule) && !empty($specialDaysSchedule[$today])) {
				$schedule = (string) $specialDaysSchedule[$today];
			}
		} elseif (is_array($specialDaysScheduleRaw) && !empty($specialDaysScheduleRaw[$today])) {
			$schedule = (string) $specialDaysScheduleRaw[$today];
		}

		if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $schedule)) {
			return false;
		}

		[$startAt, $endAt] = explode('-', $schedule);
		$start = $now->copy()->setTimeFromTimeString($startAt);
		$end = $now->copy()->setTimeFromTimeString($endAt);

		if ($end->lessThan($start)) {
			$end->addDay();
		}

		return $now->betweenIncluded($start, $end);
	}

	public function updateClientCard()
	{
		if (!isset($this->card)) {
			return false;
		}

		$balance = $this->card->balance() ?? 0;

		$clientCardAdjustment = $this->adjustments()->create(new ClientCard($balance, $this->card, $this));

		return $clientCardAdjustment;
	}

	public function updatePaymentFee()
	{
		if (!isset($this->payment)) {
			return false;
		}

		$fee = $this->payment->fee ?? 0;

		$paymentAdjustment = $this->adjustments()->create(new SimplePaymentFee($this->payment, $fee));

		return $paymentAdjustment;
	}

	public function updateFeePackagingBag()
	{
		$this->removeAdjustment(null, AdjustmentTypeProxy::FEE_PACKAGING_BAG());

		$amount = null;

		if (
			isset($this->shipping)
			&& (bool) ($this->shipping->has_packaging_fee ?? false)
			&& (float) ($this->shipping->packaging_fee ?? 0) > 0
		) {
			$amount = (float) $this->shipping->packaging_fee;
		} elseif (Cache::get('settings.checkout_packaging_of_the_order') !== null && Cache::get('settings.checkout_packaging_of_the_order') != "") {
			$amount = (float) Cache::get('settings.checkout_packaging_of_the_order');
		} elseif ($this->shippingBag == 1) {
			$amount = (float) $this->shippingBagValue;
		}

		if ($amount !== null && $amount > 0) {
			$feePackagingBagAdjustment = $this->adjustments()->create(new FeePackagingBag($amount));

			return $feePackagingBagAdjustment;
		}

		return false;
	}

	public function getShippingAdjustment(): ?Modifier
	{
		$shippingAdjustment = $this->getAdjustmentByType(AdjustmentTypeProxy::SHIPPING());
		$freeShippingAdjustmentCoupon = $this->getAdjustmentByType(AdjustmentTypeProxy::COUPON_FREE_SHIPPING());

		if (null === $freeShippingAdjustmentCoupon) {
			foreach ($this->items as $item) {
				if ($freeShippingAdjustmentCoupon = $item->getAdjustmentByType(AdjustmentTypeProxy::COUPON_FREE_SHIPPING())) {
					break;
				}
			}
		}

		if (null !== $shippingAdjustment) {
			$shippingAdjustment->display_amount = $shippingAdjustment->getAmount();

			if (null !== $freeShippingAdjustmentCoupon) {
				$shippingAdjustment->display_amount += $freeShippingAdjustmentCoupon->getAmount();
			}
		}

		return $shippingAdjustment;
	}

	public function getClientCardAdjustment(): ?Modifier
	{
		$clientCardAdjustment = $this->getAdjustmentByType(AdjustmentTypeProxy::CLIENT_CARD());

		if (null !== $clientCardAdjustment) {
			$clientCardAdjustment->display_amount = $clientCardAdjustment->getAmount();
		}

		return $clientCardAdjustment;
	}

	public function getPaymentAdjustment(): ?Modifier
	{
		$paymentAdjustment = $this->getAdjustmentByType(AdjustmentTypeProxy::PAYMENT_FEE());

		if (null !== $paymentAdjustment) {
			$paymentAdjustment->display_amount = $paymentAdjustment->getAmount();
		}

		return $paymentAdjustment;
	}

	public function getFeePackagingBagAdjustment(): ?Modifier
	{
		$feePackagingBagAdjustment = $this->getAdjustmentByType(AdjustmentTypeProxy::FEE_PACKAGING_BAG());

		if (null !== $feePackagingBagAdjustment) {
			$feePackagingBagAdjustment->display_amount = $feePackagingBagAdjustment->getAmount();
		}

		return $feePackagingBagAdjustment;
	}

	public function removeCouponAdjustments()
	{
		foreach (AdjustmentTypeProxy::CouponChoices(keys_only: true) as $value) {
			$const = Str::upper($value);
			$this->removeAdjustment(null, AdjustmentTypeProxy::$const());

			foreach ($this->items as $item) {
				$item->removeAdjustment(null, AdjustmentTypeProxy::$const());
			}
		}
	}

	public function getAdjustmentsTotalsParcels(bool $use_skip_conditions = false): object
	{
		$adjTypes = AdjustmentTypeProxy::choices();
		$returnType = $adjTypes;

		foreach ($adjTypes as $key => $value) {
			$const = Str::upper($key);
			$label = $value;

			if (!isset($returnType[$key]->type)) {
				$returnType[$key] = (object) [
					'label' => $label,
					'type'	=> AdjustmentTypeProxy::$const()
				];
			}

			$returnType[$key]->title = $this->adjustments()->byType(AdjustmentTypeProxy::$const())->first()->title ?? $label ?? null;
			$returnType[$key]->total = $this->adjustments()->byType(AdjustmentTypeProxy::$const())->total();
		}

		foreach ($this->items as $item) {
			if ($use_skip_conditions && $item->product->hidesDiscountTags()) continue;

			foreach ($adjTypes as $key => &$value) {
				$const = Str::upper($key);

				if ($use_skip_conditions && AdjustmentTypeProxy::STORE_DISCOUNT()->equals(AdjustmentTypeProxy::$const()) && Cache::get('settings.hide_store_discount') == 1) continue;
				if ($use_skip_conditions && AdjustmentTypeProxy::DESCONTO_PERC_EURO()->equals(AdjustmentTypeProxy::$const()) && isset($item->product->validDiscountTree) && count($item->product->validDiscountTree) > 0 && $item->product->validDiscountTree->first()->hide_discount == 1) continue;

				$type_total = $item->adjustments()->byType(AdjustmentTypeProxy::$const())->total();

				if (is_null($returnType[$key]->title)) {
					$returnType[$key]->title = $item->adjustments()->byType(AdjustmentTypeProxy::$const())->first()->title ?? null;
				}

				$returnType[$key]->total = $returnType[$key]->total + ($type_total);

				if ($type_total != 0) {
					if (!isset($returnType[$key]->items)) {
						$returnType[$key]->items = [];
					}

					$returnType[$key]->items[] = $item;
				}
			}
		}

		return (object) $returnType;
	}

	public function getAdjustmentsDiscountTotal(): float
	{
		$total = 0;
		$parcels = $this->getAdjustmentsTotalsParcels(true);

		foreach ($parcels as $parcel) {
			if ($parcel->total < 0) {
				$total += ($parcel->total);
			}
		}

		return abs($total);
	}

	public function hasDirectDiscounts()
	{
		foreach ($this->items as $item) {
			if ($item->product->validDirectDiscount()) {
				return true;
			}
		}

		return false;
	}

	public function hasDiscountsForProducts(Collection $ids)
	{
		$bool = false;

		foreach ($this->applyableDiscounts as $discount) {
			foreach ($discount['cart_items'] as $item) {
				if (count($ids->where('id', $item->product->id)) > 0) {
					$bool = true;
					break;
				}
			}
		}

		return $bool;
	}

	public function hasDirectDiscountsForProducts(Collection $ids)
	{
		$bool = false;

		foreach ($this->items as $item) {
			if (count($ids->where('id', $item->product->id)) > 0 && $item->product->validDirectDiscount()) {
				$bool = true;
				break;
			}
		}

		return $bool;
	}

	/**
	 * Creates a cart coupon, which is applyed after the next cart update
	 * So assuming this is a stepped checkout after the applyCoupon is called the page will reload and the cart should update
	 *
	 * @param Coupon $coupon
	 *
	 * @return CartCoupon
	 */
	public function applyCoupon(Coupon $coupon)
	{
		$existingCoupon = $this->coupons()->where('coupon_id', $coupon->id)->first();

		if (null !== $existingCoupon && $this->coupons()->count() === 1) {
			return;
		}

		$this->removeCoupon();
		$this->coupons()->attach($coupon);
	}

	public function updateCouponAdjustments(Coupon $coupon)
	{
		if ($coupon->isSpecificToProducts()) {
			$validProducts = $coupon->fetchValidProductIds($this->items->pluck('product_id'));
		}

		foreach ($this->items as $item) {
			if (!isset($validProducts) || (isset($validProducts) && $validProducts->contains('id', $item->product_id))) {
				if ($coupon->ignore_store_discount == 1) {
					$storeAdjustment = $item->adjustments()->byType(AdjustmentTypeProxy::STORE_DISCOUNT())->first();

					if (isset($storeAdjustment)) {
						$item->removeAdjustment($storeAdjustment);
					}
				}
				if ($coupon->type == CouponType::PERCENTAGE()) {
					$adjustment = $item->adjustments()->create(new CouponPerc($this, $item, $coupon));

					if ($this->activeCoupon->offers_products == 1 && $this->activeCoupon->offer_product_min_purchase_value < $this->itemsTotal()) {
						$this->activeCoupon->possible_gifts = ProductProxy::withoutEvents(function () use ($adjustment) {
							return ProductProxy::whereIn('id', $adjustment->getData('possible_gifts'))->hasStock()->get();
						});

						$this->activeCoupon->selected_gifts = $adjustment->getData('selected_gifts');
					}
				} else if ($coupon->type == CouponType::NUMERARY()) {
					$adjustment = $item->adjustments()->create(new CouponNum($this, $item, $coupon));

					if ($this->activeCoupon->offers_products == 1 && $this->activeCoupon->offer_product_min_purchase_value < $this->itemsTotal()) {
						$this->activeCoupon->possible_gifts = ProductProxy::withoutEvents(function () use ($adjustment) {
							return ProductProxy::whereIn('id', $adjustment->getData('possible_gifts'))->hasStock()->get();
						});

						$this->activeCoupon->selected_gifts = $adjustment->getData('selected_gifts');
					}
				} else if ($coupon->type == CouponType::FREESHIPPING()) {
					$this->adjustments()->create(new CouponFreeShipping($this, $coupon));
					break;
				} else if ($coupon->type == CouponType::FREEPRODUCT()) {
					$adjustment = $this->adjustments()->create(new CouponFreeProduct($this, $coupon));
					$this->activeCoupon->possible_gifts = ProductProxy::withoutEvents(function () use ($adjustment) {
						return ProductProxy::whereIn('id', $adjustment->getData('possible_gifts'))->hasStock()->get();
					});

					$this->activeCoupon->selected_gifts = $adjustment->getData('selected_gifts');

					break;
				} else if ($coupon->type == CouponType::FREEBIEOFFER()) {
					$this->adjustments()->create(new CouponFreebieOffer($this, $coupon));

					break;
				}
			}
		}
	}

	public function removeCoupon()
	{
        $coupon = $this->coupons()->first();

        if (!isset($coupon)) {
            return;
        }

		session()->forget("checkout." . $coupon->type->value() . "-" . $coupon->id . ".coupon-selected_gifts");
		session()->save();

		if (count($this->coupons) > 0) {
			$this->coupons()->sync([]);
		}
	}

	public function validateCoupon(Coupon $coupon, ?string $email = null)
	{
		$user = Auth::guard('web')->check() ? Auth::guard('web')->user() : false;

		$rules = [
			'bail',
			new IsCouponActive($coupon, $this),
			new IsStartDateValid($coupon, $this),
			new IsCouponExpired($coupon, $this),
			new HasUsesLeft($coupon, $this, $user),
			new IsUserAllowed($coupon, $this, $user, $email),
			new OrderHasMinValue($coupon, $this),
			new CanBeUsedWithDiscounts($coupon, $this),
			new CanBeUsedWithProducts($coupon, $this),
			new CanBeUsedWithMedicines($coupon, $this)
		];

		if ($coupon->type == CouponType::FREESHIPPING()) {
			$shippingAdjustment = $this->getAdjustmentByType(AdjustmentTypeProxy::SHIPPING());
			if (null !== $shippingAdjustment) {
				array_push($rules, new IsValidShippingAdjustment($coupon, $this, $shippingAdjustment));
			}

			if (isset($this->shipping) && isset($this->selectedCountry)) {
				array_push($rules, new CanBeUsedInZone($coupon, $this));
			}

			array_push($rules, new ProductsAllowFreeShipping($this));
		}

		$this->couponValidator = Validator::make(['coupon_code' => $coupon->code], [
			'coupon_code' => $rules
		], [], [
			'coupon_code' => strtolower(__('frontoffice.coupon_checkout'))
		]);

		return $this->couponValidator;
	}

	public function couponValidator()
	{
		return isset($this->couponValidator) ? $this->couponValidator : null;
	}

	public function getActiveCoupon(): ?Coupon
	{
		return isset($this->activeCoupon) ? $this->activeCoupon : null;
	}

	public function shipping(): float
	{
		if ($this instanceof Order) {
			if ($this->isEditable()) {
				return $this->shippingValue();
			} else {
				return (float) $this->shipping_price;
			}
		} else if ($this instanceof Cart) {
			return $this->shippingValue();
		}
	}

	public function payment(): float
	{
		if ($this instanceof Order) {
			if ($this->isEditable()) {
				return $this->paymentValue();
			} else {
				return (float) $this->payment_fee;
			}
		} else if ($this instanceof Cart) {
			return $this->paymentValue();
		}
	}

	public function feePackagingBag(): float
	{
		if ($this instanceof Order) {
			if ($this->isEditable()) {
				return $this->feePackagingBagValue();
			} else {
				return (float) isset($this->getFeePackagingBag->value) ? $this->getFeePackagingBag->value : 0;
			}
		} else if ($this instanceof Cart) {
			return $this->feePackagingBagValue();
		}
	}

	protected function shippingValue(): float
	{
		$shippingAdjustment = $this->getShippingAdjustment();
		return isset($shippingAdjustment) ? $shippingAdjustment->getAmount() : 0;
	}

	protected function paymentValue(): float
	{
		$paymentAdjustment = $this->getPaymentAdjustment();
		return isset($paymentAdjustment) ? $paymentAdjustment->getAmount() : 0;
	}

	protected function feePackagingBagValue(): float
	{
		$feePackagingBagAdjustment = $this->getFeePackagingBagAdjustment();
		return isset($feePackagingBagAdjustment) ? $feePackagingBagAdjustment->getAmount() : 0;
	}

	public function total(): float
	{
		if ($this instanceof Order) {
			if ($this->isEditable()) {
				return $this->totalValue();
			} else {
				return (float) $this->total;
			}
		} else if ($this instanceof Cart) {
			return $this->totalValue();
		}
	}

	protected function totalValue(): float
	{
		$total = $this->itemsTotal() + $this->adjustments()->total(/* [AdjustmentTypeProxy::OFERTA_PERCENTAGEM()->value()] */);

		$clientCardAdjustment = $this->adjustments()->byType(AdjustmentTypeProxy::CLIENT_CARD())->first();

		if (isset($clientCardAdjustment)) {
			$total += abs(floatval($clientCardAdjustment->amount));
		}

		return $total;
	}

	public function subTotal()
	{
		return (float) $this->items->sum('subTotal');
	}

	/**
	 * @inheritDoc
	 */
	public function itemCount()
	{
		if ($this instanceof Order) {
			return $this->items->sum('quantity');
		} else {
			$count = 0;
			foreach ($this->items as $item) {
				$count += $item->quantity();
			}

			return $count;
		}
	}

	public function couponDiscount(): float
	{
		$value = 0;

		if ($this instanceof Cart) {
			foreach ($this->adjustments()->relation()->get() as $adjustment) {
				if (AdjustmentTypeProxy::IsCoupon($adjustment->type)) {
					$value = $adjustment->getAmount();
				}
			}
			foreach ($this->items as $item) {
				foreach ($item->adjustments()->relation()->get() as $adjustment) {
					if (AdjustmentTypeProxy::IsCoupon($adjustment->type)) {
						$value = $adjustment->getAmount();
					}
				}
			}
		} else if ($this instanceof Order) {
		}

		return abs($value);
	}

	public function allItemsHaveFreeShipping(?ShipmentMethod $shipmentMethod = null, ?ZoneGroup $zoneGroup = null): bool
	{
		$retval = true;

		foreach ($this->items as $item) {
			if (!$item->isElegibleForFreeShipping($shipmentMethod, $zoneGroup)) {
				$retval = false;
				break;
			}
		}

		return $retval;
	}

	public function hasMNSRM(): bool
	{
		foreach ($this->items as $item) {
			if ($item->isMNSRM()) {
				return true;
			}
		}

		return false;
	}
}
