# syntax=docker/dockerfile:1.7
#
# Optional reference image for the Skywriter stage 1.5 single-site MVP control
# service and host agent. This is NOT part of the dependency-free Tiny Tickets
# core runtime; build targets control/agent are referenced by the MVP Compose
# and getting-started guide. Pin the Python base image digest for CI/production
# with:
#   docker buildx build --build-arg PYTHON_IMAGE=python:3.12-slim-bookworm@sha256:<digest> ...
ARG PYTHON_IMAGE=python:3.12-slim-bookworm

FROM ${PYTHON_IMAGE} AS base

LABEL org.opencontainers.image.title="Skywriter stage 1.5 reference services" \
      org.opencontainers.image.description="Minimal single-site Skywriter control service and KVM/libvirt host agent (MVP)" \
      org.opencontainers.image.source="https://github.com/wenzler/tiny-tickets" \
      org.opencontainers.image.licenses="GPL-3.0-only" \
      org.opencontainers.image.version="local"

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    SKYWRITER_HOST_STATE_DIR=/var/lib/skywriter \
    SKYWRITER_VM_DIR=/var/lib/skywriter/vms \
    SKYWRITER_CONTROL_STATE_FILE=/var/lib/skywriter-control/state.json

RUN groupadd --system --gid 65532 skywriter \
    && useradd --system --uid 65532 --gid 65532 --home-dir /var/lib/skywriter --shell /usr/sbin/nologin skywriter \
    && mkdir -p /opt/skywriter /var/lib/skywriter/vms /var/lib/skywriter-control \
    && chown -R 65532:65532 /var/lib/skywriter /var/lib/skywriter-control

WORKDIR /opt/skywriter
COPY --chown=root:root services/skywriter /opt/skywriter
RUN chmod -R u=rwX,go=rX /opt/skywriter

USER 65532:65532

FROM base AS control
VOLUME ["/var/lib/skywriter-control"]
EXPOSE 8443
ENV SKYWRITER_HEALTHCHECK_URL=https://127.0.0.1:8443/api/v1/healthz
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD python3 -c "import os,ssl,urllib.request; p=os.environ.get('SKYWRITER_HEALTHCHECK_URL','https://127.0.0.1:8443/api/v1/healthz'); urllib.request.urlopen(p, timeout=4, context=ssl._create_unverified_context())"
ENTRYPOINT ["python3", "/opt/skywriter/control.py"]
CMD ["--listen", "0.0.0.0:8443", "--state-file", "/var/lib/skywriter-control/state.json", "--host-agent-url", "http://skywriter-host-agent:9100"]

FROM base AS agent
VOLUME ["/var/lib/skywriter"]
EXPOSE 9100
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD python3 -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:9100/healthz', timeout=4)"
ENTRYPOINT ["python3", "/opt/skywriter/host_agent.py"]
CMD ["--listen", "0.0.0.0:9100", "--backend", "libvirt", "--state-dir", "/var/lib/skywriter", "--vm-dir", "/var/lib/skywriter/vms"]
