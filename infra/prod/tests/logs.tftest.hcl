# Journaux et proxies de confiance (RFL-24, ADR 0019). Plan sur un fournisseur simulé : ni backend ni
# identifiant AWS.

mock_provider "aws" {}

override_data {
  target = data.aws_availability_zones.available
  values = {
    names = ["eu-west-3a", "eu-west-3b", "eu-west-3c"]
  }
}

# Le fournisseur simulé renvoie une chaîne aléatoire, refusée comme politique IAM
override_data {
  target = data.aws_iam_policy_document.ecs_tasks_assume
  values = {
    json = "{}"
  }
}

override_data {
  target = data.aws_iam_policy_document.execution
  values = {
    json = "{}"
  }
}

variables {
  image_tag = "test"
}

run "journaux_vers_cloudwatch_avec_retention" {
  command = plan

  assert {
    condition     = alltrue([for container in ["app", "web"] : local.log_configuration[container].logDriver == "awslogs"])
    error_message = "Les conteneurs app et web doivent journaliser avec le pilote awslogs."
  }

  assert {
    condition     = aws_cloudwatch_log_group.main["app"].name == "/ecs/rateflow/app" && aws_cloudwatch_log_group.main["app"].retention_in_days > 0
    error_message = "Le groupe /ecs/rateflow/app doit exister avec une rétention bornée."
  }
}

run "proxies_de_confiance_bloc_du_vpc" {
  command = plan

  variables {
    vpc_cidr = "10.42.0.0/16"
  }

  assert {
    condition     = contains(local.app_environment, { name = "TRUSTED_PROXIES", value = "10.42.0.0/16" })
    error_message = "TRUSTED_PROXIES doit valoir le bloc CIDR du VPC, où se trouve l'ALB."
  }
}
