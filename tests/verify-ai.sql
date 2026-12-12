-- Run against the local or AWS database. No writes.
SELECT original_filename, status, metadata ->> 'processing_mode' AS mode,
       vector_dims(text_embedding) AS text_dims,
       vector_dims(multimodal_embedding) AS multimodal_dims,
       retry_count, error_message
FROM assets
ORDER BY created_at DESC
LIMIT 20;
