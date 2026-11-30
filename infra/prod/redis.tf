# Redis 7 à un seul nœud. Un groupe de réplication (et non aws_elasticache_cluster) est nécessaire
# pour le chiffrement en transit ; l'application s'y connecte en rediss:// (REDIS_URL, secrets.tf).

resource "aws_elasticache_subnet_group" "main" {
  name       = var.name
  subnet_ids = aws_subnet.private[*].id
}

resource "aws_elasticache_replication_group" "main" {
  replication_group_id = var.name
  description          = "Redis RateFlow"

  # Groupe de paramètres par défaut (default.redis7), choisi par AWS
  engine             = "redis"
  engine_version     = "7.1"
  node_type          = "cache.t4g.micro"
  num_cache_clusters = 1
  port               = 6379

  subnet_group_name  = aws_elasticache_subnet_group.main.name
  security_group_ids = [aws_security_group.redis.id]

  at_rest_encryption_enabled = true
  transit_encryption_enabled = true

  automatic_failover_enabled = false
  multi_az_enabled           = false
  snapshot_retention_limit   = 0
  apply_immediately          = true
}
