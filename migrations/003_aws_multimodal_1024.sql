-- AWS Titan Text V2 and Titan Multimodal G1: distinct 1024-dimensional spaces.
-- Refuse to discard any existing real embeddings. Re-embedding requires an explicit migration.
BEGIN;
DO $migration$
BEGIN
    IF (SELECT format_type(atttypid, atttypmod) FROM pg_attribute
        WHERE attrelid = 'assets'::regclass AND attname = 'text_embedding'
        AND NOT attisdropped) <> 'vector(1024)' THEN
        IF EXISTS (SELECT 1 FROM assets WHERE text_embedding IS NOT NULL) THEN
            RAISE EXCEPTION 'Existing text embeddings must be migrated explicitly';
        END IF;
        DROP INDEX IF EXISTS idx_assets_text_embedding;
        ALTER TABLE assets ALTER COLUMN text_embedding TYPE vector(1024) USING NULL::vector(1024);
    END IF;
    IF (SELECT format_type(atttypid, atttypmod) FROM pg_attribute
        WHERE attrelid = 'assets'::regclass AND attname = 'multimodal_embedding'
        AND NOT attisdropped) <> 'vector(1024)' THEN
        IF EXISTS (SELECT 1 FROM assets WHERE multimodal_embedding IS NOT NULL) THEN
            RAISE EXCEPTION 'Existing multimodal embeddings must be migrated explicitly';
        END IF;
        DROP INDEX IF EXISTS idx_assets_multimodal_embedding;
        ALTER TABLE assets ALTER COLUMN multimodal_embedding TYPE vector(1024) USING NULL::vector(1024);
    END IF;
END
$migration$;
CREATE INDEX IF NOT EXISTS idx_assets_text_embedding ON assets USING hnsw(text_embedding vector_cosine_ops);
CREATE INDEX IF NOT EXISTS idx_assets_multimodal_embedding ON assets USING hnsw(multimodal_embedding vector_cosine_ops);
COMMIT;
