# Socle de l'état Terraform (RFL-22, docs/adr/0006-infrastructure-terraform.md).
# Appliqué une seule fois par compte, avec un état local (gitignoré) : le bucket qui accueillera
# l'état distant ne peut pas stocker son propre état avant d'exister.

terraform {
  required_version = ">= 1.6"

  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = "~> 5.100"
    }
  }
}

provider "aws" {
  region = var.aws_region

  default_tags {
    tags = {
      Project   = "rateflow"
      ManagedBy = "terraform"
    }
  }
}

variable "aws_region" {
  description = "Région AWS du bucket d'état et de la table de verrouillage"
  type        = string
  default     = "eu-west-3"
}

data "aws_caller_identity" "current" {}

# Les noms de bucket S3 sont globaux : l'ID de compte garantit l'unicité.
resource "aws_s3_bucket" "state" {
  bucket = "rateflow-tfstate-${data.aws_caller_identity.current.account_id}"

  # L'historique de l'état ne doit jamais disparaître par un destroy accidentel
  lifecycle {
    prevent_destroy = true
  }
}

resource "aws_s3_bucket_versioning" "state" {
  bucket = aws_s3_bucket.state.id

  versioning_configuration {
    status = "Enabled"
  }
}

resource "aws_s3_bucket_server_side_encryption_configuration" "state" {
  bucket = aws_s3_bucket.state.id

  rule {
    apply_server_side_encryption_by_default {
      sse_algorithm = "AES256"
    }
  }
}

resource "aws_s3_bucket_public_access_block" "state" {
  bucket = aws_s3_bucket.state.id

  block_public_acls       = true
  block_public_policy     = true
  ignore_public_acls      = true
  restrict_public_buckets = true
}

resource "aws_s3_bucket_ownership_controls" "state" {
  bucket = aws_s3_bucket.state.id

  rule {
    object_ownership = "BucketOwnerEnforced"
  }
}

# L'état contient des secrets : refus de tout accès hors TLS
resource "aws_s3_bucket_policy" "state" {
  bucket = aws_s3_bucket.state.id
  policy = data.aws_iam_policy_document.state.json

  depends_on = [aws_s3_bucket_public_access_block.state]
}

data "aws_iam_policy_document" "state" {
  statement {
    sid       = "DenyInsecureTransport"
    effect    = "Deny"
    actions   = ["s3:*"]
    resources = [aws_s3_bucket.state.arn, "${aws_s3_bucket.state.arn}/*"]

    principals {
      type        = "*"
      identifiers = ["*"]
    }

    condition {
      test     = "Bool"
      variable = "aws:SecureTransport"
      values   = ["false"]
    }
  }
}

resource "aws_dynamodb_table" "lock" {
  name         = "rateflow-tflock"
  billing_mode = "PAY_PER_REQUEST"
  hash_key     = "LockID"

  attribute {
    name = "LockID"
    type = "S"
  }
}

output "state_bucket" {
  description = "Bucket S3 de l'état Terraform (à reporter dans infra/prod/backend.hcl)"
  value       = aws_s3_bucket.state.bucket
}

output "lock_table" {
  description = "Table DynamoDB de verrouillage de l'état"
  value       = aws_dynamodb_table.lock.name
}
