BEGIN;

DROP INDEX IF EXISTS idx_assets_text_embedding;

ALTER TABLE assets
ALTER COLUMN text_embedding
TYPE VECTOR(1024)
USING NULL::VECTOR(1024);

CREATE INDEX idx_assets_text_embedding
ON assets
USING hnsw(text_embedding vector_cosine_ops);

COMMIT;