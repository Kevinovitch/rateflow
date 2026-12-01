# Rôle de déploiement continu (ADR 0007) : condition de confiance OIDC et ARN de la politique.
# Plan sur un fournisseur simulé : ni backend ni identifiant AWS. Les comparaisons passent par
# jsonencode, les deux côtés n'ayant pas le même type (ensembles d'un côté, tuples de l'autre).

mock_provider "aws" {}

override_data {
  target = data.aws_caller_identity.current
  values = {
    account_id = "123456789012"
  }
}

# Le fournisseur simulé renvoie une chaîne aléatoire, refusée comme politique IAM ou de bucket
override_data {
  target = data.aws_iam_policy_document.state
  values = {
    json = "{}"
  }
}

override_data {
  target = data.aws_iam_policy_document.github_deploy_assume
  values = {
    json = "{}"
  }
}

override_data {
  target = data.aws_iam_policy_document.github_deploy
  values = {
    json = "{}"
  }
}

variables {
  github_oidc_sub_prefix = "repo:Kevinovitch@28735317/rateflow@1476448222"
}

run "role_assumable_uniquement_par_l_environnement_production_du_depot" {
  command = plan

  assert {
    condition     = aws_iam_role.github_deploy.name == "rateflow-github-deploy"
    error_message = "Le rôle de déploiement doit s'appeler rateflow-github-deploy."
  }

  assert {
    condition = (
      aws_iam_openid_connect_provider.github.url == "https://token.actions.githubusercontent.com"
      && aws_iam_openid_connect_provider.github.client_id_list == toset(["sts.amazonaws.com"])
    )
    error_message = "Le fournisseur OIDC doit être celui de GitHub Actions, audience sts.amazonaws.com."
  }

  assert {
    condition = jsonencode({
      for condition in data.aws_iam_policy_document.github_deploy_assume.statement[0].condition :
      condition.variable => sort(condition.values)
      }) == jsonencode({
      "token.actions.githubusercontent.com:aud" = ["sts.amazonaws.com"]
      "token.actions.githubusercontent.com:sub" = ["repo:Kevinovitch@28735317/rateflow@1476448222:environment:production"]
    })
    error_message = "La confiance doit être limitée à l'audience STS et à l'environnement production du dépôt."
  }
}

run "politique_limitee_aux_ressources_rateflow" {
  command = plan

  assert {
    condition = jsonencode({
      for statement in data.aws_iam_policy_document.github_deploy.statement :
      statement.sid => sort(statement.resources)
      }) == jsonencode({
      EcrAuth = ["*"]
      EcrPush = [
        "arn:aws:ecr:eu-west-3:123456789012:repository/rateflow-app",
        "arn:aws:ecr:eu-west-3:123456789012:repository/rateflow-web",
      ]
      EcrDescribeImages = [
        "arn:aws:ecr:eu-west-3:123456789012:repository/rateflow-app",
        "arn:aws:ecr:eu-west-3:123456789012:repository/rateflow-web",
      ]
      EcsService        = ["arn:aws:ecs:eu-west-3:123456789012:service/rateflow/rateflow"]
      EcsTaskDefinition = ["*"]
      EcsRunMigrations  = ["arn:aws:ecs:eu-west-3:123456789012:task-definition/rateflow:*"]
      EcsDescribeTasks  = ["arn:aws:ecs:eu-west-3:123456789012:task/rateflow/*"]
      AlbDescribe       = ["*"]
      PassEcsRoles = [
        "arn:aws:iam::123456789012:role/rateflow-ecs-execution",
        "arn:aws:iam::123456789012:role/rateflow-ecs-task",
      ]
    })
    error_message = "Une déclaration de la politique de déploiement vise d'autres ressources que celles de RateFlow."
  }

  # Push : envoi des couches et du manifeste, plus BatchGetImage (HEAD du manifeste par docker push)
  assert {
    condition = jsonencode(one([
      for statement in data.aws_iam_policy_document.github_deploy.statement :
      sort(statement.actions) if statement.sid == "EcrPush"
      ])) == jsonencode([
      "ecr:BatchCheckLayerAvailability",
      "ecr:BatchGetImage",
      "ecr:CompleteLayerUpload",
      "ecr:InitiateLayerUpload",
      "ecr:PutImage",
      "ecr:UploadLayerPart",
    ])
    error_message = "La déclaration EcrPush doit accorder exactement les actions du push, BatchGetImage compris."
  }

  # Présence d'un tag seulement : ni liste des dépôts ni autre lecture
  assert {
    condition = jsonencode(one([
      for statement in data.aws_iam_policy_document.github_deploy.statement :
      sort(statement.actions) if statement.sid == "EcrDescribeImages"
    ])) == jsonencode(["ecr:DescribeImages"])
    error_message = "La déclaration EcrDescribeImages ne doit accorder que ecr:DescribeImages."
  }

  assert {
    condition = jsonencode([
      for condition in one([
        for statement in data.aws_iam_policy_document.github_deploy.statement :
        statement.condition if statement.sid == "PassEcsRoles"
      ]) : [condition.test, condition.variable, sort(condition.values)]
    ]) == jsonencode([["StringEquals", "iam:PassedToService", ["ecs-tasks.amazonaws.com"]]])
    error_message = "iam:PassRole doit être limité au service ecs-tasks.amazonaws.com."
  }
}

# Ancien format, sans identifiants : refusé par GitHub quand les sujets immuables sont actifs
run "prefixe_sans_identifiants_refuse" {
  command = plan

  variables {
    github_oidc_sub_prefix = "repo:Kevinovitch/rateflow"
  }

  expect_failures = [var.github_oidc_sub_prefix]
}

# Le préfixe s'arrête au dépôt : le suffixe :environment:production est ajouté par le rôle
run "prefixe_avec_suffixe_refuse" {
  command = plan

  variables {
    github_oidc_sub_prefix = "repo:Kevinovitch@28735317/rateflow@1476448222:environment:production"
  }

  expect_failures = [var.github_oidc_sub_prefix]
}
