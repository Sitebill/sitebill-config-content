FROM python:3.12-slim

# Узел сбора контент-фабрики: один процесс, без привилегий, состояние (ключ узла) — в томе /data.
ENV PYTHONUNBUFFERED=1 PYTHONDONTWRITEBYTECODE=1 DATA_DIR=/data
WORKDIR /app
# Базовый образ — без Telegram. Образ с адаптером Telegram (MTProto): docker build --build-arg REQUIREMENTS=requirements-telegram.txt -t content-node-telegram .
ARG REQUIREMENTS=requirements.txt
COPY requirements.txt requirements-telegram.txt ./
RUN pip install --no-cache-dir -r ${REQUIREMENTS}
COPY content_node ./content_node
RUN useradd --system --uid 10001 node && mkdir /data && chown node /data
USER node
VOLUME /data
HEALTHCHECK --interval=60s --start-period=90s --timeout=5s CMD python -m content_node.health || exit 1
CMD ["python", "-m", "content_node"]
