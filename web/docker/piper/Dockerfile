# Piper, the local voice-over (brief: one option that stays on the platform).
# Its HTTP server answers POST / {"text": "..."} with a WAV, in the private
# network only: no port is published.
FROM python:3.12-slim
RUN pip install --no-cache-dir "piper-tts[http]==1.3.0"
WORKDIR /voices
RUN python -m piper.download_voices fr_FR-siwis-medium
EXPOSE 5000
CMD ["python", "-m", "piper.http_server", "--host", "0.0.0.0", "--port", "5000", "-m", "fr_FR-siwis-medium"]
