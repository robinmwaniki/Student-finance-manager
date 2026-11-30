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

## CSV imports

CSV import remains a preview-first workflow. The preview compares expense category labels with the user's active categories and identifies unmatched values. The user must either select an existing category or explicitly confirm keeping the imported label as a new category before the import can be committed.

No transaction or taxonomy rows are written during preview. The confirmation writes all validated records in one database transaction. Import rows are always associated with the authenticated user's categories and tags.
