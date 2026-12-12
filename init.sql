
-- Enable vector similarity search
CREATE EXTENSION IF NOT EXISTS vector;

-- ==========================================
-- Assets table
-- ==========================================

CREATE TABLE IF NOT EXISTS assets (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),

    -- File information
    original_filename VARCHAR(255) NOT NULL,
    storage_path TEXT NOT NULL UNIQUE,
    mime_type VARCHAR(100) NOT NULL,
    file_size BIGINT NOT NULL,

    -- Processing information
    status VARCHAR(20) NOT NULL DEFAULT 'PENDING',
    error_message TEXT,
    retry_count INTEGER NOT NULL DEFAULT 0,

    -- AI-generated information
    summary TEXT,
    transcription TEXT,
    metadata JSONB NOT NULL DEFAULT '{}'::jsonb,

    -- Semantic search embeddings
    text_embedding VECTOR(1024),
    multimodal_embedding VECTOR(1408),

    -- Timestamps
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    processed_at TIMESTAMPTZ,

    -- Data integrity constraints
    CONSTRAINT chk_asset_status CHECK (
        status IN (
            'PENDING',
            'PROCESSING',
            'COMPLETED',
            'FAILED'
        )
    ),

    CONSTRAINT chk_file_size CHECK (
        file_size > 0
    ),

    CONSTRAINT chk_retry_count CHECK (
        retry_count >= 0
    )
);

-- ==========================================
-- Traditional indexes
-- ==========================================

CREATE INDEX IF NOT EXISTS idx_assets_status
    ON assets (status);

CREATE INDEX IF NOT EXISTS idx_assets_created_at
    ON assets (created_at DESC);

CREATE INDEX IF NOT EXISTS idx_assets_mime_type
    ON assets (mime_type);

-- Optimize the worker's pending job lookup
CREATE INDEX IF NOT EXISTS idx_assets_pending
    ON assets (created_at)
    WHERE status = 'PENDING';

-- ==========================================
-- Vector similarity indexes
-- ==========================================

CREATE INDEX IF NOT EXISTS idx_assets_text_embedding
    ON assets
    USING hnsw (text_embedding vector_cosine_ops);

CREATE INDEX IF NOT EXISTS idx_assets_multimodal_embedding
    ON assets
    USING hnsw (multimodal_embedding vector_cosine_ops);

-- ==========================================
-- Automatic timestamp updates
-- ==========================================

CREATE OR REPLACE FUNCTION update_asset_timestamp()
RETURNS TRIGGER AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS trg_assets_updated_at ON assets;

CREATE TRIGGER trg_assets_updated_at
BEFORE UPDATE ON assets
FOR EACH ROW
EXECUTE FUNCTION update_asset_timestamp();

ALTER TABLE assets
ADD COLUMN IF NOT EXISTS claim_token UUID;

ALTER TABLE assets
ADD COLUMN IF NOT EXISTS next_attempt_at TIMESTAMPTZ
NOT NULL DEFAULT NOW();

CREATE INDEX IF NOT EXISTS idx_assets_processing
ON assets(updated_at)
WHERE status = 'PROCESSING';