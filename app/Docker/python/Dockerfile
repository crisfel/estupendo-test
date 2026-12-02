# syntax=docker/dockerfile:1
#
# Imagen Python 3.12 para FastAPI, proveedor simulado y worker de contingencia.
# El contexto de build es la raíz del repositorio.

FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1

WORKDIR /srv

COPY app/Python/requirements.txt /srv/requirements.txt

RUN pip install --no-cache-dir -r /srv/requirements.txt

COPY app/Python/ /srv/

RUN useradd --create-home --uid 10001 appuser \
    && mkdir -p /data \
    && chown -R appuser:appuser /srv /data

USER appuser

WORKDIR /srv

EXPOSE 8000
