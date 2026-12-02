# Un groupe de journaux par conteneur de la tâche ; rétention courte (environnement de démo).
# /ecs/rateflow/app : lignes JSON de Monolog, chacune avec extra.request_id pendant une requête HTTP,
# à interroger avec CloudWatch Logs Insights (ADR 0019, README).

resource "aws_cloudwatch_log_group" "main" {
  for_each = toset(["app", "web"])

  name              = "/ecs/${var.name}/${each.key}"
  retention_in_days = 7
}
