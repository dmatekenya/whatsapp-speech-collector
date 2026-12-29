"""Drive the real conversation engine with fake messages and a fake channel.

Used by scripts/chat_simulator.py and the scenario tests. Each call stores an
inbound message (and, for voice notes, a stored recording with the given
duration) the way the webhook and worker would, runs the engine, and sends
the reply through a channel that records messages instead of calling Twilio.
Never point it at the real database.
"""

import hashlib
import uuid
from dataclasses import dataclass
from datetime import UTC, datetime, timedelta

from sqlalchemy import select

from src.channels.base import META, TWILIO
from src.channels.meta import MetaChannel, to_wa_id
from src.channels.twilio import TwilioChannel
from src.conversation.engine import respond
from src.conversation.outbound import SKIP_PURPOSE, send_outbound
from src.storage.db import get_sync_sessionmaker
from src.storage.audio import apply_audio_origin, apply_length_flag
from src.storage.duplicates import relink_duplicates
from src.storage.models import InboundMessage, OutboundMessage, Participant, Recording

FAKE_ACCOUNT = "AC" + "0" * 32


@dataclass
class Sent:
    """One message the bot sent."""

    outbound_id: int
    body: str
    prompt_id: str | None  # set for image messages
    media_url: str | None
    sid: str
    # Buttons or list rows, as (id, title, description); Meta only.
    options: tuple[tuple[str, str, str], ...] = ()

    @property
    def is_image(self) -> bool:
        return self.prompt_id is not None

    def __str__(self) -> str:
        header = f"[image {self.prompt_id}]\n" if self.is_image else ""
        return header + self.body


def _options(interactive: dict | None) -> tuple[tuple[str, str, str], ...]:
    if not interactive:
        return ()
    action = interactive["action"]
    if interactive["type"] == "button":
        return tuple((b["reply"]["id"], b["reply"]["title"], "") for b in action["buttons"])
    return tuple((r["id"], r["title"], r.get("description", "")) for s in action["sections"] for r in s["rows"])


class RecordingChannel(TwilioChannel):
    """Parses like Twilio; sends into a list and returns fake message SIDs.
    Buttons and lists go through Meta's adapter, which checks WhatsApp's limits."""

    def __init__(self) -> None:
        super().__init__(FAKE_ACCOUNT, "fake-token", "+10000000000")
        self._meta = MetaChannel(None, None, sends_disabled=True)
        self.sent: list[tuple[str, str, str | None, str | None]] = []  # (sid, to, body, url)

    def _fake_sid(self) -> str:
        return f"SM{uuid.uuid4().hex}"

    def send_text(self, to: str, body: str, status_callback: str | None = None) -> str:
        sid = self._fake_sid()
        self.sent.append((sid, to, body, None))
        return sid

    def send_media(
        self, to: str, media_url: str, caption: str | None = None, status_callback: str | None = None
    ) -> str:
        sid = self._fake_sid()
        self.sent.append((sid, to, caption, media_url))
        return sid


    def send_reply_buttons(self, to: str, body: str, action: dict, image_url: str | None = None) -> str:
        sid = self._meta.send_reply_buttons(to, body, action, image_url)
        self.sent.append((sid, to, body, image_url))
        return sid

    def send_interactive_list(self, to: str, body: str, action: dict) -> str:
        sid = self._meta.send_interactive_list(to, body, action)
        self.sent.append((sid, to, body, None))
        return sid


class ChatHarness:
    """provider: whose messages to imitate, "twilio" or "meta" (which has buttons)."""

    def __init__(
        self,
        phone_number: str,
        channel: RecordingChannel | None = None,
        start: datetime | None = None,
        provider: str = TWILIO,
    ) -> None:
        self.phone_number = phone_number
        self.provider = provider
        # Title -> (id, kind) of the latest button or list row with that title.
        self.options: dict[str, tuple[str, str]] = {}
        self.channel = channel or RecordingChannel()
        self.now = start or datetime.now(UTC)
        self.last_prompt_sid: str | None = None
        self.last_audio_hash: str | None = None
        self.factory = get_sync_sessionmaker()

    def advance(self, **delta: float) -> None:
        self.now += timedelta(**delta)

    # ========
    # MESSAGES
    # ========
    def text(self, body: str, reply_to: str | None = None) -> list[Sent]:
        payload = {"Body": body, "NumMedia": "0"}
        if reply_to:
            payload["OriginalRepliedMessageSid"] = reply_to
        return self._turn("SM", payload, "text")

    def tap(self, title: str) -> list[Sent]:
        """Tap a button or list row by its title (the latest one sent with that title)."""
        reply_id, kind = self.options[title]
        return self.tap_id(reply_id, title, kind)

    def tap_id(self, reply_id: str, title: str = "x", kind: str = "button_reply") -> list[Sent]:
        return self._turn("SM", {"interactive": {"type": kind, kind: {"id": reply_id, "title": title}}}, "text")

    def voice(
        self,
        seconds: float,
        reply: bool = False,
        duplicate: bool = False,
        reply_to: str | None = None,
        origin: str = "unknown",
        active_seconds: float | None = None,
    ) -> list[Sent]:
        """A voice note. origin: recorded, forwarded, uploaded or unknown (Twilio).
        active_seconds: as the worker measures it (None: not measured, no speech check)."""
        payload = {"Body": "", "NumMedia": "1", "MediaContentType0": "audio/ogg"}
        if reply_to or (reply and self.last_prompt_sid):
            payload["OriginalRepliedMessageSid"] = reply_to or self.last_prompt_sid
        return self._turn(
            "MM", payload, "audio", seconds=seconds, duplicate=duplicate, origin=origin, active_seconds=active_seconds
        )

    def image(self) -> list[Sent]:
        return self._turn("MM", {"Body": "", "NumMedia": "1", "MediaContentType0": "image/jpeg"}, "other")

    def media(self, content_type: str) -> list[Sent]:
        return self._turn("MM", {"Body": "", "NumMedia": "1", "MediaContentType0": content_type}, "other")

    # ======
    # A TURN
    # ======
    def _store(
        self,
        prefix: str,
        payload: dict[str, str],
        message_type: str,
        seconds: float | None,
        duplicate: bool,
        origin: str = "unknown",
        active_seconds: float | None = None,
    ) -> str:
        sid = f"{prefix}{uuid.uuid4().hex}"
        if self.provider == META:
            payload = self._meta_payload(sid, payload)
        else:
            payload = {"MessageSid": sid, "From": f"whatsapp:{self.phone_number}", **payload}
        if payload.get("NumMedia") == "1":
            payload["MediaUrl0"] = f"https://api.twilio.com/2010-04-01/Accounts/{FAKE_ACCOUNT}/Messages/{sid}/Media/ME{uuid.uuid4().hex}"
        with self.factory() as db:
            participant = db.scalar(select(Participant).where(Participant.phone_number == self.phone_number))
            message = InboundMessage(
                message_sid=sid,
                channel=self.provider,
                sender=self.phone_number,
                message_type=message_type,
                raw_payload=payload,
                status="processed",
                participant_id=participant.participant_id if participant else None,
                received_at=self.now,
            )
            db.add(message)
            db.flush()
            if message_type == "audio" and participant is not None:
                digest = self.last_audio_hash if (duplicate and self.last_audio_hash) else hashlib.sha256(sid.encode()).hexdigest()
                self.last_audio_hash = digest
                recording = Recording(
                    inbound_message_id=message.id,
                    participant_id=participant.participant_id,
                    status="stored",
                    duration_s=seconds,
                    active_seconds=active_seconds,
                    content_sha256=digest,
                )
                apply_audio_origin(recording, origin)  # as the worker does
                apply_length_flag(recording)
                db.add(recording)
                db.flush()
                relink_duplicates(db, digest)
            db.commit()
        return sid

    def _meta_payload(self, sid: str, payload: dict) -> dict:
        """The same message as Meta's webhook would deliver it."""
        message = {"id": sid, "from": to_wa_id(self.phone_number), "timestamp": str(int(self.now.timestamp()))}
        content_type = payload.get("MediaContentType0", "")
        if "interactive" in payload:
            message |= {"type": "interactive", "interactive": payload["interactive"]}
        elif content_type:
            kind = content_type.split("/")[0]
            kind = kind if kind in ("audio", "image", "video") else "document"
            message |= {"type": kind, kind: {"id": uuid.uuid4().hex, "mime_type": content_type}}
            if kind == "audio":
                message["audio"]["voice"] = True
        else:
            message |= {"type": "text", "text": {"body": payload["Body"]}}
        if payload.get("OriginalRepliedMessageSid"):
            message["context"] = {"id": payload["OriginalRepliedMessageSid"]}
        return {"message": message, "metadata": {}}

    def _turn(
        self,
        prefix: str,
        payload: dict[str, str],
        message_type: str,
        seconds: float | None = None,
        duplicate: bool = False,
        origin: str = "unknown",
        active_seconds: float | None = None,
    ) -> list[Sent]:
        sid = self._store(prefix, payload, message_type, seconds, duplicate, origin, active_seconds)
        pending = respond(sid, now=self.now)
        if pending:
            send_outbound(pending[0], self.channel, self.now)
        with self.factory() as db:
            inbound_id = db.scalar(select(InboundMessage.id).where(InboundMessage.message_sid == sid))
            rows = db.scalars(
                select(OutboundMessage).where(OutboundMessage.inbound_message_id == inbound_id).order_by(OutboundMessage.sequence)
            ).all()
        urls = {sent_sid: url for sent_sid, _, _, url in self.channel.sent}
        sent = [
            Sent(
                row.id, row.body, row.media_prompt_id, urls.get(row.provider_message_id), row.provider_message_id or "",
                _options(row.interactive),
            )
            for row in rows
        ]
        for row in rows:
            kind = "list_reply" if row.interactive and row.interactive["type"] == "list" else "button_reply"
            self.options.update({title: (reply_id, kind) for reply_id, title, _ in _options(row.interactive)})
            if row.assignment_id is not None and row.provider_message_id and row.purpose != SKIP_PURPOSE:
                self.last_prompt_sid = row.provider_message_id
        return sent
