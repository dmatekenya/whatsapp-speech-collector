"""Skipped prompts: why, by whom and when; and prompts retired because many speakers skip them.

Skips from before this migration all came from the retake limit, so they get
skip_source retake_limit. When they happened wasn't stored: skipped_at stays null.

A contributor skip frees its place in the session, so the replacement has the
same position: (session_id, position) is now unique among the other assignments.

Revision ID: a6d3f8b1c920
Revises: 2f91b861dc04
"""

import sqlalchemy as sa
from alembic import op

revision = "a6d3f8b1c920"
down_revision = "2f91b861dc04"
branch_labels = None
depends_on = None


def upgrade() -> None:
    op.add_column("assignments", sa.Column("skip_reason", sa.Text()))
    op.add_column("assignments", sa.Column("skip_category", sa.Text()))
    op.add_column("assignments", sa.Column("skip_source", sa.Text()))
    op.add_column("assignments", sa.Column("skipped_at", sa.DateTime(timezone=True)))
    op.execute("UPDATE assignments SET skip_source = 'retake_limit' WHERE status = 'skipped'")
    op.create_check_constraint(
        "ck_assignments_skip_source", "assignments", "skip_source IN ('contributor', 'retake_limit')"
    )
    op.create_check_constraint(
        "ck_assignments_skip_category",
        "assignments",
        "skip_category IN ('prompt_problem', 'sensitive', 'personal_fit', 'other')",
    )
    op.create_check_constraint(
        "ck_assignments_contributor_skip_complete",
        "assignments",
        "skip_source IS DISTINCT FROM 'contributor' OR (status = 'skipped' AND skip_reason IS NOT NULL"
        " AND skip_category IS NOT NULL AND skipped_at IS NOT NULL)",
    )
    op.drop_constraint("uq_assignments_session_position", "assignments", type_="unique")
    op.create_index(
        "uq_assignments_session_position",
        "assignments",
        ["session_id", "position"],
        unique=True,
        postgresql_where=sa.text("skip_source IS DISTINCT FROM 'contributor'"),
    )

    op.create_table(
        "prompt_retirements",
        sa.Column("id", sa.BigInteger(), primary_key=True),
        sa.Column("prompt_id", sa.Text(), sa.ForeignKey("prompts.prompt_id"), nullable=False, index=True),
        sa.Column("rule", sa.Text(), nullable=False),
        sa.Column("skip_speakers", sa.Integer(), nullable=False),
        sa.Column("personal_fit_speakers", sa.Integer(), nullable=False),
        sa.Column("offered_speakers", sa.Integer(), nullable=False),
        sa.Column("created_at", sa.DateTime(timezone=True), server_default=sa.func.now(), nullable=False),
        sa.Column("reactivated_at", sa.DateTime(timezone=True)),
        sa.Column("note", sa.Text()),
        sa.CheckConstraint("rule IN ('skips', 'all_reasons')", name="ck_prompt_retirements_rule"),
    )
    op.create_index(
        "uq_prompt_retirements_open",
        "prompt_retirements",
        ["prompt_id"],
        unique=True,
        postgresql_where=sa.text("reactivated_at IS NULL"),
    )


def downgrade() -> None:
    op.drop_table("prompt_retirements")
    op.drop_index("uq_assignments_session_position", table_name="assignments")
    # The old constraint covers every assignment: move skipped ones after the session's last position.
    op.execute("""
        UPDATE assignments a SET position = moved.position
        FROM (
            SELECT s.id, last.position + row_number() OVER (PARTITION BY s.session_id ORDER BY s.id) AS position
            FROM assignments s
            JOIN (SELECT session_id, max(position) AS position FROM assignments GROUP BY session_id) last
              ON last.session_id = s.session_id
            WHERE s.skip_source = 'contributor'
        ) moved
        WHERE moved.id = a.id
    """)
    op.create_unique_constraint("uq_assignments_session_position", "assignments", ["session_id", "position"])
    for name in ("contributor_skip_complete", "skip_category", "skip_source"):
        op.drop_constraint(f"ck_assignments_{name}", "assignments", type_="check")
    for name in ("skipped_at", "skip_source", "skip_category", "skip_reason"):
        op.drop_column("assignments", name)
