# AWS n'accepte dans la description d'un security group et de ses règles que les caractères
# a-zA-Z0-9. _-:/()#,@[]+=&;{}!$* : une apostrophe ou un accent fait échouer l'apply, pas le validate.
# Plan sur un fournisseur simulé : ni backend ni identifiant AWS.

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

run "descriptions_des_security_groups_acceptees_par_aws" {
  command = plan

  assert {
    condition = alltrue([
      for description in [
        aws_security_group.alb.description,
        aws_security_group.tasks.description,
        aws_security_group.db.description,
        aws_security_group.redis.description,
        aws_vpc_security_group_ingress_rule.alb_http.description,
        aws_vpc_security_group_egress_rule.alb_to_tasks.description,
        aws_vpc_security_group_ingress_rule.tasks_from_alb.description,
        aws_vpc_security_group_egress_rule.tasks_https.description,
        aws_vpc_security_group_egress_rule.tasks_to_db.description,
        aws_vpc_security_group_egress_rule.tasks_to_redis.description,
        aws_vpc_security_group_ingress_rule.db_from_tasks.description,
        aws_vpc_security_group_ingress_rule.redis_from_tasks.description,
      ] : can(regex("^[a-zA-Z0-9. _:/()#,@+=&;{}!$*\\[\\]-]*$", description))
    ])
    error_message = "Une description de security group ou de règle contient un caractère refusé par AWS (apostrophe, accent...)."
  }
}
