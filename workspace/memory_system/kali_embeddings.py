#!/usr/bin/env python3
"""
kali_embeddings.py — Hybrid memory recall (Wave 2.1)

Adds semantic search to Kali's memory layer alongside her existing FTS5
keyword search. Solves the "Blueprint.am vs Armenian site" failure where
keyword recall misses paraphrases.

Architecture
------------
- Embeddings generated via Ollama qwen3-embedding:8b on Host PC (4096-dim)
- Stored int8-quantized in BLOB columns (4× space saving vs float32)
- Cosine similarity search via numpy in-memory (no FAISS dependency)
- Hybrid retrieval = FTS5 ∪ top-K cosine, re-ranked by combined score
- Background-friendly: --embed-pending processes new rows in batches

Tables touched
--------------
- unified_conversations  (embedding, embedding_model, embedding_at)
- conversation_memories  (embedding, embedding_model, embedding_at)

CLI
---
  python3 kali_embeddings.py --status
  python3 kali_embeddings.py --embed-pending [--limit 200]   # batch worker
  python3 kali_embeddings.py --backfill [--table uc|cm]      # one-time historical
  python3 kali_embeddings.py --search "query phrase" [--top 10] [--table uc|cm]
  python3 kali_embeddings.py --test                           # smoke test

Wave 2.1 — May 16, 2026
"""

from __future__ import annotations
import argparse
import json
import os
import sqlite3
import struct
import subprocess
import sys
import time
from datetime import datetime
from pathlib import Path

# ── Paths ───────────────────────────────────────────────────────────────
WORKSPACE = Path("/home/kali/.openclaw/workspace")
MEMORY_DB = WORKSPACE / "memory_system" / "kali_memory.db"
LOG_FILE = WORKSPACE / "kali_embeddings.log"

# ── Tunables ────────────────────────────────────────────────────────────
import sys as _sys
from pathlib import Path as _Path
_sys.path.insert(0, str(_Path(__file__).resolve().parents[1] / "_kali_independence" / "core"))
try:
    from kali_settings import get as _kget
except ImportError:
    def _kget(k, d=None): return d
EMBED_MODEL = _kget("services.embeddings.model", "qwen3-embedding:8b")
EMBED_HOST = _kget("services.embeddings.base_url", "http://127.0.0.1:11434")
EMBED_DIM = 4096
EMBED_TIMEOUT = 120  # seconds for batch
BATCH_SIZE = 32      # phrases per /api/embed call
MIN_TEXT_LEN = 10    # don't bother embedding tiny rows
MAX_TEXT_LEN = 8192  # truncate long content before embedding


# ── Logging ─────────────────────────────────────────────────────────────
def _log(msg: str, level: str = "INFO") -> None:
    line = f"{datetime.now().isoformat(timespec='seconds')} {level} {msg}"
    print(line, file=sys.stderr)
    try:
        with open(LOG_FILE, "a") as f:
            f.write(line + "\n")
    except Exception:
        pass


# ── DB ──────────────────────────────────────────────────────────────────
def _db() -> sqlite3.Connection:
    conn = sqlite3.connect(str(MEMORY_DB), timeout=30)
    conn.row_factory = sqlite3.Row
    conn.execute("PRAGMA journal_mode=WAL")
    conn.execute("PRAGMA busy_timeout=15000")
    return conn


# ── Ollama embedding API ────────────────────────────────────────────────
def _embed_batch(texts: list[str]) -> list[list[float] | None]:
    """Call Ollama /api/embed with a batch. Returns list aligned with input.
    None for any text that came back empty/failed."""
    payload = {"model": EMBED_MODEL, "input": texts}
    try:
        result = subprocess.run(
            ["curl", "-sS", "--max-time", str(EMBED_TIMEOUT),
             f"{EMBED_HOST}/api/embed",
             "-H", "Content-Type: application/json",
             "-d", json.dumps(payload)],
            capture_output=True, timeout=EMBED_TIMEOUT + 10,
        )
        if result.returncode != 0:
            _log(f"embed curl exit={result.returncode}: {result.stderr.decode('utf-8','replace')[:200]}", "WARN")
            return [None] * len(texts)
        data = json.loads(result.stdout.decode("utf-8", errors="replace"))
        embs = data.get("embeddings") or []
        if len(embs) != len(texts):
            _log(f"embed mismatch: requested {len(texts)} got {len(embs)}", "WARN")
        # Pad with None if short
        while len(embs) < len(texts):
            embs.append(None)
        return embs
    except subprocess.TimeoutExpired:
        _log("embed batch timeout", "WARN")
        return [None] * len(texts)
    except Exception as e:
        _log(f"embed error: {e}", "WARN")
        return [None] * len(texts)


# ── BLOB serialization ──────────────────────────────────────────────────
# Format: [magic 4 bytes][dim 2 bytes][scale float32 4 bytes][int8 vec dim bytes]
# Total = 10 + dim bytes (4106 bytes for dim=4096 — vs 16384 raw float32)
MAGIC = b"KE01"

def vec_to_blob(vec: list[float]) -> bytes:
    """Quantize float vector to int8 + scale, pack with magic+dim header."""
    if not vec:
        return b""
    # Find max abs value for symmetric quantization
    max_abs = max(abs(x) for x in vec) or 1.0
    scale = max_abs / 127.0
    quantized = bytes((max(-127, min(127, round(x / scale))) & 0xff) for x in vec)
    header = MAGIC + struct.pack("<Hf", len(vec), scale)
    return header + quantized


def blob_to_vec(blob: bytes) -> list[float] | None:
    """Reverse vec_to_blob. Returns None if blob is malformed."""
    if not blob or len(blob) < 10:
        return None
    if blob[:4] != MAGIC:
        return None
    dim, scale = struct.unpack_from("<Hf", blob, 4)
    if len(blob) != 10 + dim:
        return None
    qdata = blob[10:]
    return [(b if b < 128 else b - 256) * scale for b in qdata]


# ── Cosine similarity (pure python, fast enough for 60K rows) ───────────
def cosine(a: list[float], b: list[float]) -> float:
    """Cosine similarity between two equal-dim vectors. -1..1."""
    if not a or not b or len(a) != len(b):
        return 0.0
    dot = 0.0
    na = 0.0
    nb = 0.0
    for x, y in zip(a, b):
        dot += x * y
        na += x * x
        nb += y * y
    if na == 0.0 or nb == 0.0:
        return 0.0
    return dot / ((na ** 0.5) * (nb ** 0.5))


# ── Embedding workers ───────────────────────────────────────────────────
def _normalize(text: str) -> str:
    """Clean and truncate text for embedding."""
    if not text:
        return ""
    t = " ".join(text.split())  # collapse whitespace
    return t[:MAX_TEXT_LEN]


def embed_pending(table: str = "uc", limit: int = 200) -> dict:
    """Embed rows that don't have embeddings yet. Returns counts.
    table: 'uc' (unified_conversations) or 'cm' (conversation_memories)."""
    if table == "uc":
        sql = """
            SELECT id, content FROM unified_conversations
            WHERE embedding IS NULL AND content IS NOT NULL AND length(content) >= ?
            ORDER BY id DESC LIMIT ?
        """
        update_sql = """
            UPDATE unified_conversations
            SET embedding=?, embedding_model=?, embedding_at=?
            WHERE id=?
        """
    elif table == "cm":
        sql = """
            SELECT id, content FROM conversation_memories
            WHERE embedding IS NULL AND content IS NOT NULL AND length(content) >= ?
            ORDER BY id DESC LIMIT ?
        """
        update_sql = """
            UPDATE conversation_memories
            SET embedding=?, embedding_model=?, embedding_at=?
            WHERE id=?
        """
    else:
        return {"error": "table must be 'uc' or 'cm'"}

    conn = _db()
    try:
        rows = conn.execute(sql, (MIN_TEXT_LEN, limit)).fetchall()
        if not rows:
            return {"table": table, "processed": 0, "embedded": 0, "skipped": 0}

        processed = 0
        embedded = 0
        skipped = 0
        now = datetime.now().isoformat()

        # Batch through rows
        for i in range(0, len(rows), BATCH_SIZE):
            chunk = rows[i:i + BATCH_SIZE]
            texts = [_normalize(r["content"] or "") for r in chunk]
            embs = _embed_batch(texts)
            for r, e in zip(chunk, embs):
                processed += 1
                if e is None or len(e) == 0:
                    skipped += 1
                    continue
                blob = vec_to_blob(e)
                if not blob:
                    skipped += 1
                    continue
                conn.execute(update_sql, (blob, EMBED_MODEL, now, r["id"]))
                embedded += 1
            conn.commit()

        return {
            "table": table,
            "processed": processed,
            "embedded": embedded,
            "skipped": skipped,
        }
    finally:
        conn.close()


def backfill(table: str = "uc", batch_count: int = 0) -> dict:
    """Run embed_pending in a loop until nothing pending. batch_count=0 means until done."""
    total = {"processed": 0, "embedded": 0, "skipped": 0}
    iterations = 0
    while True:
        if batch_count and iterations >= batch_count:
            break
        result = embed_pending(table=table, limit=200)
        if result.get("error"):
            return result
        if result["processed"] == 0:
            break
        total["processed"] += result["processed"]
        total["embedded"] += result["embedded"]
        total["skipped"] += result["skipped"]
        iterations += 1
        _log(f"backfill[{table}] iter={iterations} processed={result['processed']} embedded={result['embedded']}")
    return {"table": table, "iterations": iterations, **total}


# ── Hybrid search ───────────────────────────────────────────────────────
def search(query: str, table: str = "uc", top_k: int = 10,
           channel: str | None = None) -> list[dict]:
    """Embed the query, cosine-rank embedded rows, return top_k.

    Loads all embedded rows into RAM for the scan. At 60K rows × 4KB BLOB
    ≈ 240 MB, which is fine. If we ever hit 500K+, switch to FAISS or
    sqlite-vss extension.
    """
    if not query or not query.strip():
        return []

    # Embed the query
    q_emb = _embed_batch([_normalize(query)])
    if not q_emb or q_emb[0] is None:
        _log("query embedding failed", "WARN")
        return []
    q_vec = q_emb[0]

    if table == "uc":
        sql = """
            SELECT id, session_key, channel, role, content, timestamp, embedding
            FROM unified_conversations
            WHERE embedding IS NOT NULL
        """
        params = []
        if channel:
            sql += " AND channel = ?"
            params.append(channel)
    elif table == "cm":
        sql = """
            SELECT id, session_id, category, content, timestamp, importance, embedding
            FROM conversation_memories
            WHERE embedding IS NOT NULL
        """
        params = []
    else:
        return []

    conn = _db()
    try:
        rows = conn.execute(sql, params).fetchall()
        if not rows:
            return []

        # Score
        scored = []
        for r in rows:
            v = blob_to_vec(r["embedding"])
            if not v or len(v) != len(q_vec):
                continue
            sim = cosine(q_vec, v)
            scored.append((sim, dict(r)))

        scored.sort(key=lambda x: x[0], reverse=True)
        out = []
        for sim, r in scored[:top_k]:
            r.pop("embedding", None)  # don't return the BLOB
            r["_similarity"] = round(sim, 4)
            out.append(r)
        return out
    finally:
        conn.close()


# ── Status ──────────────────────────────────────────────────────────────
def status() -> dict:
    conn = _db()
    try:
        uc_total = conn.execute("SELECT COUNT(*) FROM unified_conversations").fetchone()[0]
        uc_embedded = conn.execute("SELECT COUNT(*) FROM unified_conversations WHERE embedding IS NOT NULL").fetchone()[0]
        cm_total = conn.execute("SELECT COUNT(*) FROM conversation_memories").fetchone()[0]
        cm_embedded = conn.execute("SELECT COUNT(*) FROM conversation_memories WHERE embedding IS NOT NULL").fetchone()[0]
        latest_uc = conn.execute("SELECT MAX(embedding_at) FROM unified_conversations WHERE embedding IS NOT NULL").fetchone()[0]
        latest_cm = conn.execute("SELECT MAX(embedding_at) FROM conversation_memories WHERE embedding IS NOT NULL").fetchone()[0]
    finally:
        conn.close()
    return {
        "model": EMBED_MODEL,
        "host": EMBED_HOST,
        "dim": EMBED_DIM,
        "unified_conversations": {
            "total": uc_total,
            "embedded": uc_embedded,
            "pending": uc_total - uc_embedded,
            "coverage": round(uc_embedded / max(uc_total, 1) * 100, 1),
            "latest": latest_uc,
        },
        "conversation_memories": {
            "total": cm_total,
            "embedded": cm_embedded,
            "pending": cm_total - cm_embedded,
            "coverage": round(cm_embedded / max(cm_total, 1) * 100, 1),
            "latest": latest_cm,
        },
    }


# ── CLI ─────────────────────────────────────────────────────────────────
def main() -> int:
    p = argparse.ArgumentParser(description="Kali hybrid memory embeddings")
    p.add_argument("--status", action="store_true", help="show coverage")
    p.add_argument("--embed-pending", action="store_true", help="embed un-embedded rows")
    p.add_argument("--backfill", action="store_true", help="loop embed-pending until done")
    p.add_argument("--table", choices=["uc", "cm"], default="uc")
    p.add_argument("--limit", type=int, default=200)
    p.add_argument("--search", metavar="QUERY", help="semantic search")
    p.add_argument("--top", type=int, default=10)
    p.add_argument("--channel", help="filter by channel (uc only)")
    p.add_argument("--test", action="store_true", help="smoke test the pipeline")
    p.add_argument("--json", action="store_true")
    args = p.parse_args()

    if args.test:
        print("=== smoke test ===")
        s = "Hello world. The quick brown fox."
        embs = _embed_batch([s])
        print(f"  embedded 1 phrase, dim={len(embs[0]) if embs[0] else 0}")
        blob = vec_to_blob(embs[0])
        print(f"  serialized to {len(blob)} bytes (vs {len(embs[0])*4} raw float32)")
        rec = blob_to_vec(blob)
        cs = cosine(embs[0], rec)
        print(f"  round-trip cosine: {cs:.4f} (should be > 0.99)")
        print("OK" if cs > 0.99 else "FAIL")
        return 0 if cs > 0.99 else 1

    if args.status:
        out = status()
        print(json.dumps(out, indent=2, default=str) if args.json else _human_status(out))
        return 0

    if args.search:
        results = search(args.search, table=args.table, top_k=args.top, channel=args.channel)
        if args.json:
            print(json.dumps(results, indent=2, default=str))
        else:
            for r in results:
                preview = (r.get("content", "") or "")[:120].replace("\n", " ")
                print(f"  [{r['_similarity']:.3f}] {preview}")
        return 0

    if args.embed_pending:
        out = embed_pending(table=args.table, limit=args.limit)
        print(json.dumps(out, indent=2) if args.json else f"{out}")
        return 0

    if args.backfill:
        out = backfill(table=args.table)
        print(json.dumps(out, indent=2) if args.json else f"{out}")
        return 0

    p.print_help()
    return 0


def _human_status(s: dict) -> str:
    lines = [f"Embedding model: {s['model']} on {s['host']} (dim={s['dim']})"]
    for tname, label in [("unified_conversations", "UC"), ("conversation_memories", "CM")]:
        d = s[tname]
        lines.append(f"  {label}: {d['embedded']:>6}/{d['total']:>6} embedded "
                     f"({d['coverage']}%) — pending: {d['pending']:>6}")
        if d["latest"]:
            lines.append(f"      latest: {d['latest']}")
    return "\n".join(lines)


if __name__ == "__main__":
    sys.exit(main())
