"""Acceso a MySQL con aiomysql: pool, transacciones y errores saneados.

Los errores nunca incluyen SQL, credenciales ni valores de filas. Solo se
propaga un código corto para diagnóstico (``query_failed:1062``, etc.).
"""
from __future__ import annotations

import asyncio
from contextlib import asynccontextmanager
from typing import AsyncIterator

import aiomysql

from app.config import Settings


class RepositoryError(Exception):
    """Fallo de persistencia con mensaje apto para logs y respuestas."""


def safe_error_code(exc: BaseException) -> str:
    args = getattr(exc, "args", ())
    if args and isinstance(args[0], int):
        return str(args[0])
    return type(exc).__name__


class Database:
    """Pool de conexiones compartido por FastAPI y por el worker."""

    def __init__(self, settings: Settings) -> None:
        self._settings = settings
        self._pool: aiomysql.Pool | None = None

    @property
    def is_open(self) -> bool:
        return self._pool is not None

    async def connect(self) -> None:
        if self._pool is not None:
            return
        try:
            self._pool = await aiomysql.create_pool(
                host=self._settings.database_host,
                port=self._settings.database_port,
                user=self._settings.database_user,
                password=self._settings.database_password,
                db=self._settings.database_name,
                charset="utf8mb4",
                autocommit=True,
                minsize=self._settings.database_pool_min_size,
                maxsize=self._settings.database_pool_max_size,
                connect_timeout=self._settings.database_connect_timeout_seconds,
                cursorclass=aiomysql.DictCursor,
            )
        except (aiomysql.Error, OSError) as exc:
            raise RepositoryError(f"connect_failed:{safe_error_code(exc)}") from exc

    async def close(self) -> None:
        if self._pool is None:
            return
        pool, self._pool = self._pool, None
        pool.close()
        try:
            await pool.wait_closed()
        except (aiomysql.Error, OSError):
            pass

    def _require_pool(self) -> aiomysql.Pool:
        if self._pool is None:
            raise RepositoryError("database_not_connected")
        return self._pool

    @asynccontextmanager
    async def connection(self) -> AsyncIterator[aiomysql.Connection]:
        pool = self._require_pool()
        try:
            async with pool.acquire() as conn:
                yield conn
        except RepositoryError:
            raise
        except (aiomysql.Error, OSError) as exc:
            raise RepositoryError(f"connection_failed:{safe_error_code(exc)}") from exc

    @asynccontextmanager
    async def transaction(self) -> AsyncIterator[aiomysql.Connection]:
        async with self.connection() as conn:
            try:
                await conn.begin()
            except (aiomysql.Error, OSError) as exc:
                raise RepositoryError(f"begin_failed:{safe_error_code(exc)}") from exc
            try:
                yield conn
            except BaseException:
                try:
                    await conn.rollback()
                except (aiomysql.Error, OSError):
                    pass
                raise
            else:
                try:
                    await conn.commit()
                except (aiomysql.Error, OSError) as exc:
                    raise RepositoryError(f"commit_failed:{safe_error_code(exc)}") from exc

    async def execute(self, sql: str, params: tuple | None = None) -> int:
        async with self.connection() as conn:
            return await self._execute_on(conn, sql, params)

    async def _execute_on(
        self, conn: aiomysql.Connection, sql: str, params: tuple | None = None
    ) -> int:
        try:
            async with conn.cursor() as cursor:
                await cursor.execute(sql, params or ())
                return cursor.rowcount
        except (aiomysql.Error, OSError) as exc:
            raise RepositoryError(f"query_failed:{safe_error_code(exc)}") from exc

    async def fetch_one(self, sql: str, params: tuple | None = None) -> dict | None:
        try:
            async with self.connection() as conn:
                async with conn.cursor() as cursor:
                    await cursor.execute(sql, params or ())
                    return await cursor.fetchone()
        except (aiomysql.Error, OSError) as exc:
            raise RepositoryError(f"query_failed:{safe_error_code(exc)}") from exc

    async def fetch_all(self, sql: str, params: tuple | None = None) -> list[dict]:
        try:
            async with self.connection() as conn:
                async with conn.cursor() as cursor:
                    await cursor.execute(sql, params or ())
                    return list(await cursor.fetchall())
        except (aiomysql.Error, OSError) as exc:
            raise RepositoryError(f"query_failed:{safe_error_code(exc)}") from exc

    async def ping(self) -> bool:
        try:
            await asyncio.wait_for(self.fetch_one("SELECT 1 AS ok"), timeout=2.0)
            return True
        except (RepositoryError, asyncio.TimeoutError, TimeoutError):
            return False
