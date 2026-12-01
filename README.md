# Cart discounts

Use `Cart::addCode($code, $productDiscounts, $customerId)` to validate and add a code. Pass `null` for a guest. Invalid codes throw `DiscountCodeInvalidException`; an already-applied discount is a successful no-op. Call `ShoppingCart::validateCodes($cart, $customerId)` when loading a cart and before payment. It removes invalid codes, saves the cart when necessary, and returns entries containing `code`, `reason`, and `message`.

Discount minimum and maximum spend are inclusive bounds on the net goods total, excluding VAT and delivery. A null maximum has no upper bound; above a non-null `max_spend` the discount does not apply. Goods and delivery discounts are capped at the remaining corresponding net total when discounts are stacked.