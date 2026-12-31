"""review_items: the clips queued for tier-3 review (scripts/sample_for_review.py).

Readable by the supervision gateway's read-only role and sc_readonly, only where those
roles exist (the droplet). It holds participant IDs, never names or phone numbers.

Revision ID: c3f8d1a6e094
Revises: b7e4a9c2d031
"""

import sqlalchemy as sa
from alembic import op
from sqlalchemy.dialects.postgresql import JSONB

revision = "c3f8d1a6e094"
down_revision = "b7e4a9c2d031"
branch_labels = None
depends_on = None

GRANTS = """
DO $$
DECLARE reader text;
BEGIN
    FOR reader IN SELECT rolname FROM pg_roles WHERE rolname IN ('masakhane_supervision_ro', 'sc_readonly')
    LOOP
        EXECUTE format('GRANT SELECT ON review_items TO %I', reader);
    END LOOP;
END $$;
"""


# =======
# UPGRADE
# =======
def upgrade() -> None:
    op.create_table(
        "review_items",
        sa.Column("id", sa.BigInteger(), primary_key=True),
        sa.Column("recording_id", sa.BigInteger(),
                  sa.ForeignKey("recordings.id", name="fk_review_items_recording_id"), nullable=False),
        sa.Column("participant_id", sa.Text(), nullable=False),
        sa.Column("task_type", sa.Text(), nullable=False),
        sa.Column("reason", sa.Text(), nullable=False),
        sa.Column("rule", sa.Text(), nullable=False),
        sa.Column("priority", sa.SmallInteger(), nullable=False),
        sa.Column("details", JSONB(), nullable=False, server_default=sa.text("'{}'::jsonb")),
        sa.Column("run_id", sa.Text()),
        sa.Column("status", sa.Text(), nullable=False, server_default="open"),
        sa.Column("created_at", sa.DateTime(timezone=True), nullable=False, server_default=sa.func.now()),
        sa.Column("updated_at", sa.DateTime(timezone=True), nullable=False, server_default=sa.func.now()),
        sa.UniqueConstraint("recording_id", "rule", name="uq_review_items_recording_rule"),
        sa.CheckConstraint("reason IN ('baseline', 'flag', 'escalation', 'manual')", name="ck_review_items_reason"),
        sa.CheckConstraint("status IN ('open', 'reviewed', 'cancelled')", name="ck_review_items_status"),
    )
    op.create_index("ix_review_items_participant_type_reason", "review_items",
                    ["participant_id", "task_type", "reason"])
    op.create_index("ix_review_items_rule", "review_items", ["rule"])
    op.create_index("ix_review_items_status", "review_items", ["status"])
    op.execute(GRANTS)


# =========
# DOWNGRADE
# =========
def downgrade() -> None:
    op.drop_table("review_items")
