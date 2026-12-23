# Simplified medicine and opening-stock import

From Medicines, download the seven-column UTF-8 CSV. A medicine-only row requires only brand_name. For opening stock, fill quantity (sale units), purchase_cost (per sale unit), actual batch_number, expires_at (YYYY-MM-DD when tracked), and optionally sale_price. Select the authorized receiving location once and confirm opening stock. A blank stock section creates only the medicine. Optional older catalog columns (generic_name, dosage_form, barcode, unit settings) remain recognized; existing medicine codes and identifiers are preserved.

Example for a disposable QA tenant:

```csv
brand_name,strength,quantity,purchase_cost,sale_price,expires_at,batch_number
QA Medicine,10 mg,5,2,3,2035-12-31,LOT-QA
QA Catalog Only,20 mg,,,,,
```

Expected: two catalog records, one five-unit opening-stock batch, one stock movement and a balanced 10 AFN opening-stock accounting journal. Replaying this CSV must reject the existing batch without increasing stock. Invalid rows roll back the entire import. Inventory and accounting permissions and receiving-branch scope apply when stock is present. The day-close setting remains enforced.

The existing web creation form displays an automatically generated medicine code and preserves codes on editing. Hosted mobile creation allows omission; legacy integrations may supply a stable code. Installed Android/iOS/Windows offline creation and sync require separate practical verification. No migrations or production data changes are included. CI must pass and the exact production baseline must be confirmed before deployment.
