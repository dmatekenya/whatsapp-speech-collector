"""The language each participant chose for the bot's messages (null: not chosen yet).

Revision ID: b7e4a9c2d031
Revises: a6d3f8b1c920
"""

import sqlalchemy as sa
from alembic import op

revision = "b7e4a9c2d031"
down_revision = "a6d3f8b1c920"
branch_labels = None
depends_on = None


def upgrade() -> None:
    op.add_column("participants", sa.Column("bot_language", sa.Text()))


def downgrade() -> None:
    op.drop_column("participants", "bot_language")
