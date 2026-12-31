# Deleting a Category or a Payment method never leaves a Subscription without one

A Subscription always has a Category, so a Household always has a fallback Category. A new Household is seeded with it ("Uncategorised", named in its creator's language) and it is marked by a flag, not found by its name, because names are plain Household text that can be renamed and never re-translated. It can be renamed but not deleted.

Deleting any other Category moves its Subscriptions to the fallback in the same transaction, before the Category goes. Nothing is asked of the person: a Category is a convenience, and "Uncategorised" is a safe place to land. The delete dialog says where they go.

A Payment method is optional on a Subscription, so deleting one leaves its Subscriptions with none. Nothing is moved.

The ticket that adds Subscriptions (#13) must keep both rules: `category_id` must not cascade or be set to null on delete, and `payment_method_id` is nullable and set to null on delete. `DeleteCategory` is where the move belongs.

Both lists are changed by whoever holds the permission to change all of the Household's data (Owner and Editor by default), through their own abilities (`manageCategories`, `managePaymentMethods`), so a role can later be given one without the other. Everyone in the Household can see them.
