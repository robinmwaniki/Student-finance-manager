# Transaction categories and tags

## Managing your taxonomy

Open **Categories & tags** from the authenticated workspace navigation.

- Categories are private to the signed-in account and are separated into income and expense types.
- New accounts receive a stable set of built-in defaults the first time the category list is loaded. Provisioning is idempotent.
- Custom categories support a name, color and optional icon. Names are normalized for duplicate checks, so capitalization and repeated spaces do not create duplicates.
- Categories and tags can be renamed or archived. They are not hard-deleted from this workflow.
- Tags are reusable suggestions. Entering a new tag on a transaction adds it to the user's tag catalog.

## Transaction history

Income and expense records retain the text label captured when the record was saved. The optional category relationship is owner-scoped and is used for taxonomy management; renaming or archiving a category does not rewrite historical transaction labels.

Archived categories and tags are excluded from new-entry suggestions. Existing transaction labels remain visible.

## CSV and XLSX imports

CSV/XLSX imports remain preview-first. The preview compares imported category labels with the user's active categories and identifies unmatched values. For expense rows with no source category, deterministic merchant/keyword rules may suggest one of the signed-in user's active expense categories. Each suggestion includes its reason and is only a preselection in the review form; the user can change it or choose no category.

Suggestions are generated without external services, do not create categories, and do not write transaction data. Ambiguous or unsupported descriptions receive no suggestion. Imported category labels take precedence, and unmatched labels still require explicit review/confirmation before a new category can be created.

No transaction or taxonomy rows are written during preview. Confirmation writes all validated records in one database transaction. Import rows are always associated with the authenticated user's categories and tags.
