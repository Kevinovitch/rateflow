# ALB public en HTTP seul (pas encore de domaine ni de certificat) ; il interroge /health,
# sonde de disponibilité qui vérifie PostgreSQL et Redis (ADR 0004).

resource "aws_lb" "main" {
  name                       = var.name
  load_balancer_type         = "application"
  internal                   = false
  subnets                    = aws_subnet.public[*].id
  security_groups            = [aws_security_group.alb.id]
  drop_invalid_header_fields = true
}

resource "aws_lb_target_group" "web" {
  name        = "${var.name}-web"
  vpc_id      = aws_vpc.main.id
  target_type = "ip"
  protocol    = "HTTP"
  port        = 8080

  # Déploiements plus rapides : les requêtes de l'API sont courtes
  deregistration_delay = 30

  # /health borne chaque dépendance à 2 s (ADR 0004) : réponse sous le timeout de 5 s.
  # Une tâche saine est en service après 2 × 15 s, une tâche malade retirée après 3 × 15 s.
  health_check {
    path                = "/health"
    protocol            = "HTTP"
    matcher             = "200"
    interval            = 15
    timeout             = 5
    healthy_threshold   = 2
    unhealthy_threshold = 3
  }
}

resource "aws_lb_listener" "http" {
  load_balancer_arn = aws_lb.main.arn
  port              = 80
  protocol          = "HTTP"

  default_action {
    type             = "forward"
    target_group_arn = aws_lb_target_group.web.arn
  }
}
