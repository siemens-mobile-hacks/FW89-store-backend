FROM python:3.13-alpine
RUN pip install --no-cache-dir gunicorn==25.1.0
WORKDIR /app
COPY api.py logs.py ./
USER 65534:65534
CMD ["gunicorn", "--no-control-socket", "--bind=0.0.0.0:8000", "--workers=2", "api:application"]
