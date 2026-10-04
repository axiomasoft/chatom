# pplx-01 — cloud metadata deny-list and gitleaks CLI licensing

**Tool:** perplexity search (owner-requested support, 2026-10-03). Provenance data, not authority; the executor cites vendor URLs in code comments.

## Q1 — metadata endpoints

| Platform | Addresses / names | Vendor doc (as cited) |
|:--|:--|:--|
| AWS EC2 IMDS | 169.254.169.254, fd00:ec2::254 | AWS "Access instance metadata" |
| AWS EKS Pod Identity | 169.254.170.23, fd00:ec2::23 | AWS "EKS Pod Identity Agent" |
| AWS ECS task metadata | 169.254.170.2 | AWS "Task metadata endpoint v2" |
| Alibaba ECS/ENS | 100.100.100.200 | Alibaba "Instance metadata" |
| Oracle OCI | 192.0.0.192 | Oracle "Retrieve predefined instance metadata" |
| Azure IMDS | 169.254.169.254 | Microsoft "Azure Instance Metadata Service" |
| Azure WireServer | 168.63.129.16 | Microsoft "Metadata Security Protocol overview" |
| GCP | metadata.google.internal, metadata.goog, 169.254.169.254, fd20:ce::254 | Google "Metadata overview / Query metadata" |
| Tencent CVM | metadata.tencentyun.com (no fixed IP documented) | Tencent "Viewing Instance Metadata" |

## Q2 — gitleaks

`GITLEAKS_LICENSE` applies only to `gitleaks/gitleaks-action`; the CLI/container needs none. `detect` is deprecated in
current releases; use `gitleaks git --redact <path>`. Pin image tag/digest. Checkout with `fetch-depth: 0` for history scan.
Source: github.com/gitleaks/gitleaks README. Tag `ghcr.io/gitleaks/gitleaks:v8.24.2` confirmed by `docker manifest inspect` at design time.
