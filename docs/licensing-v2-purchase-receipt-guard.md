# Purchase stock posting commit protection

`BusinessOS:Licensing:PurchaseReceiptCommitGuard` is separately opt-in in the normal LAN host. With it enabled, standard inventory posting for an existing goods receipt and the one-step purchase flow both recheck licensing immediately before the final explicit SQLite commit. The default is off; the separate inventory adjustment option is unchanged. Existing user and terminal permission checks apply.

The standard path leaves the previously captured receipt pending if the guard blocks the commit, rolling back its posted marker, order progress, stock and sync event. The one-step path rolls back its purchase order, receipt, invoice, any associated payment, stock and sync event together. No external payment action is initiated by these tests. The integration fixture retries after authorization becomes valid, and a standard replay does not duplicate stock or sync events.

This does not cover order creation, pending receipt capture, standalone invoice or payment paths, or installed-service validation. No production flags, routes, records or POS behavior changed.
