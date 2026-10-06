# pplx-01 — S3-compatible object storage for bench/CI

**Tool:** perplexity-web search, 2026-10-06 (first attempt failed: daemon "still starting"; retried same query).
**Query:** MinIO community edition Docker image distribution status 2025 2026: did MinIO stop publishing minio/minio docker
images and binaries? What are recommended S3-compatible alternatives for CI testing (Garage, SeaweedFS, versitygw,
adobe/s3mock, RustFS)?

## Answer (condensed, facts kept verbatim in substance)

- MinIO stopped publishing official Community Edition binaries and container updates in October 2025 (confirmed by
  github.com/minio/minio issue #21647 by 2025-10-18); by 2026-04-25 the CE repository was archived and marked
  "no longer maintained". CE is distributed as source only (AGPLv3); historical artifacts remain "for reference" with
  no updates. Pinning an old MinIO image is only a temporary reproducibility measure.
- Alternatives are not interchangeable: SeaweedFS, Garage, VersityGW, RustFS are real services/gateways; Adobe S3Mock is a
  test mock (no auth / presigned-expiry fidelity).
- Recommendation for a Laravel/Flysystem integration suite: SeaweedFS. Documented single-container start:
  `docker run --rm -p 127.0.0.1:8333:8333 -e AWS_ACCESS_KEY_ID=ci-access -e AWS_SECRET_ACCESS_KEY=ci-secret
  -e S3_BUCKET=ci-bucket chrislusf/seaweedfs` (S3 on 8333, bucket created). Pin a tested release tag or digest.
- Laravel env: `AWS_ENDPOINT=http://<service>:8333`, `AWS_USE_PATH_STYLE_ENDPOINT=true`, region `us-east-1`.
- Wait for an authenticated S3 operation (not just an open port); isolate parallel workers by bucket/prefix; destroy after
  the job. Garage has documented authorization differences; RustFS publishes its own maturity warning.

Sources: github.com/minio/minio/issues/21647 · github.com/minio/minio · madewithlove.com/blog/thanks-for-all-the-buckets ·
github.com/seaweedfs/seaweedfs · garagehq.deuxfleurs.fr/documentation/reference-manual/s3-compatibility · github.com/adobe/S3Mock ·
hub.docker.com/r/rustfs/rustfs

## Impact

D26 §2: bench object storage = SeaweedFS (`chrislusf/seaweedfs`, tag pinned at P11.1 execution and recorded in
`bench/versions.lock.json`); MinIO is not used (audit G-02/G-03 wording "MinIO" is satisfied by "S3-compatible").
