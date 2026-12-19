FROM debian:trixie-slim
RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates \
        python3 \
        python3-pil \
        zbar-tools \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /tests
COPY test_qr.py .
# arguments select tests, e.g. PayloadTest or PayloadTest.test_header; without them all tests run
ENTRYPOINT ["python3", "test_qr.py"]
