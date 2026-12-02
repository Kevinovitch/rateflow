# Clés JWT (RFL-44, ADR 0018) : Terraform crée les trois secrets mais ne leur donne aucune valeur,
# déposée par infra/scripts/jwt-keys.sh. Plan sur un fournisseur simulé : ni backend ni identifiant AWS.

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

run "secrets_jwt_crees_sans_valeur" {
  command = plan

  assert {
    condition = toset([for secret in aws_secretsmanager_secret.jwt : secret.name]) == toset([
      "rateflow/prod/JWT_SECRET_KEY",
      "rateflow/prod/JWT_PUBLIC_KEY",
      "rateflow/prod/JWT_PASSPHRASE",
    ])
    error_message = "Les trois secrets JWT (clé privée, clé publique, passphrase) doivent exister."
  }

  assert {
    condition     = alltrue([for name in keys(aws_secretsmanager_secret_version.main) : !startswith(name, "JWT_")])
    error_message = "Aucune valeur de clé JWT ne doit passer par Terraform ni par son état (ADR 0018)."
  }
}
