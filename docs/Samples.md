# Samples from saved import profiles

Download the sample CSV from a saved profile to see its primary source headers. The file uses UTF-8, commas and one fictional record. It reflects the saved mappings, including their exact spelling, and shows source-side values before transformations. Use a test catalog and preview the completed file before applying an import.

- Replace sample identifiers and values with the delivery data. For alternative identity matching, supply the exact Magento attribute values. An alternative identity profile configured to create products also needs the separate SKU and required product values.
- Adjust the example to match your transformations. A sample may show decimal commas, split segments or extra input columns. Use actual lookup keys and values that satisfy your conditions. When filters are configured, fill their source columns with matching values.
- Prepare the secondary file separately when the profile uses a join. Match the primary and secondary key values. Use the unprefixed column names shown in the sample notes. The importer adds the configured prefix during the join.
- For stock imports, use an existing, enabled MSI source if mapped. When the source column is absent, the profile uses its configured default. Use absolute quantities or signed adjustments according to the saved profile. Replace example audit values with the actual expected quantity or export timestamp where mapped.
- For supplier offers, match the approved crosswalk and use the next delivery version. Incremental deliveries require the previous accepted base version, or `0` for the first delivery, and the intended operation.
- For deliveries with a version or full-snapshot manifest, use the same version throughout the file and enter the actual full row count as the manifest. Satisfy the saved profile’s minimum row count before previewing.
- For Catalog imports, supply Magento-specific values such as attribute options and exact category paths. Keep optional catalog actions blank until you intend to apply them. Profiles with no explicit mapping may need one to distinguish control or helper columns from Magento attributes.

If the saved source uses a different format, delimiter, encoding or record path, convert the completed sample to match or use a separate CSV test profile.
