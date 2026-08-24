CREATE TABLE IF NOT EXISTS usuarios_login (
    id INT AUTO_INCREMENT PRIMARY KEY,
    codigo VARCHAR(50) NOT NULL UNIQUE,
    nombre VARCHAR(120) NOT NULL,
    rol VARCHAR(80) NOT NULL DEFAULT 'Soporte TI',
    password_hash VARCHAR(255) NOT NULL,
    activo TINYINT(1) NOT NULL DEFAULT 1,
    ultimo_acceso DATETIME NULL,
    creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO usuarios_login (codigo, nombre, rol, password_hash, activo)
VALUES
('admin', 'Administrador Soporte', 'Administrador', '$2y$12$cPiibqWUqlVAhq8aaCgJQuKLdhlB7zZEqb/GRy6lmDsDAGw8/tlpy', 1),
('soporte1', 'Soporte 1', 'Soporte TI', '$2y$12$lS3k0HOVFaZ34kAGf5yQEerNihjqb9t/Oxucp0/ZnZyQesX8nsnMO', 1),
('soporte2', 'Soporte 2', 'Soporte TI', '$2y$12$wY7T27icpd69kNlZw8ljS.ScTYL/kNOuoiqxvu.IDWPlTpHcjV7.2', 1)
ON DUPLICATE KEY UPDATE
    nombre = VALUES(nombre),
    rol = VALUES(rol),
    password_hash = VALUES(password_hash),
    activo = VALUES(activo);

-- Credenciales iniciales:
-- codigo: admin     clave: Admin1234
-- codigo: soporte1  clave: Soporte1234
-- codigo: soporte2  clave: Soporte1234
-- Usuario: BHenriquez  Contraseña: 5220
