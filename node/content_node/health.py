"""Проверка живости для Docker: heartbeat недавно отметил файл."""
import os
import sys
import time

path = os.path.join(os.environ.get("DATA_DIR", "/data"), "alive")
try:
    sys.exit(0 if time.time() - int(open(path).read()) < 180 else 1)
except (OSError, ValueError):
    sys.exit(1)
