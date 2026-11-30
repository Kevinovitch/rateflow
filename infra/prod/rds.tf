# PostgreSQL 16 mono-AZ, au plus petit gabarit : environnement de démo, détruit entre deux sessions.
# Le groupe de paramètres par défaut de PostgreSQL 16 impose TLS (rds.force_ssl = 1).

resource "aws_db_subnet_group" "main" {
  name       = var.name
  subnet_ids = aws_subnet.private[*].id
}

resource "aws_db_instance" "main" {
  identifier = var.name

  engine                     = "postgres"
  engine_version             = "16"
  auto_minor_version_upgrade = true
  instance_class             = "db.t4g.micro"

  allocated_storage = 20
  storage_type      = "gp3"
  storage_encrypted = true

  db_name  = "rateflow"
  username = "rateflow"
  password = random_password.db.result

  db_subnet_group_name   = aws_db_subnet_group.main.name
  vpc_security_group_ids = [aws_security_group.db.id]
  publicly_accessible    = false
  multi_az               = false

  backup_retention_period = 1
  copy_tags_to_snapshot   = true

  # Destroy propre : aucune protection ni instantané final
  deletion_protection = false
  skip_final_snapshot = true
  apply_immediately   = true
}
