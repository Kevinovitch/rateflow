terraform {
  required_version = ">= 1.6"

  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = "~> 5.100"
    }
    random = {
      source  = "hashicorp/random"
      version = "~> 3.7"
    }
  }

  # Configuration partielle : le bucket (qui porte l'ID de compte) est fourni à l'init,
  #   terraform init -backend-config=backend.hcl
  # (voir backend.hcl.example et infra/README.md).
  backend "s3" {
    key            = "prod/terraform.tfstate"
    region         = "eu-west-3"
    dynamodb_table = "rateflow-tflock"
    encrypt        = true
  }
}
