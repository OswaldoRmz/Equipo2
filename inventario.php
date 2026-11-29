<?php
// =====================================================================
// INVENTARIO
// Catálogo informativo de equipos con búsqueda, filtros, orden y paginación
// (los préstamos se piden desde la app móvil).
// =====================================================================
require_once 'config/conexion.php';
require_once 'includes/paginacion.php';

// Equipos por página (diseño de Figma: 8 tarjetas)
const EQUIPOS_POR_PAGINA = 8;

// Rol con acceso al panel de administración (tabla rol)
if (!defined('ROL_ADMINISTRADOR')) {
    define('ROL_ADMINISTRADOR', 1);
}

// Usuario en sesión y datos de la empresa (pie de página)
$usuario = usuarioActual();
$empresa = obtenerDatosEmpresa($pdo);

// Rol del usuario: el administrador ve además «Panel de administración» en el menú de su nombre
$esAdministrador = $usuario !== null && (int)$usuario['id_rol'] === ROL_ADMINISTRADOR;

// URL del inventario conservando los filtros actuales (un filtro nuevo regresa a la página 1)
function urlFiltro(array $overrides = []): string {
    $query = array_merge($_GET, $overrides);
    unset($query['solicitar']);
    if (!array_key_exists('pagina', $overrides) || (int)$overrides['pagina'] <= 1) {
        unset($query['pagina']);
    }
    return 'inventario.php?' . http_build_query($query);
}

// Búsqueda, filtros (categoría y disponibilidad) y orden
$busqueda       = trim($_GET['q'] ?? '');
$catSeleccion   = (int)($_GET['categoria'] ?? 0);
$dispSeleccion  = $_GET['disponibilidad'] ?? 'todos';
$ordenSeleccion = $_GET['orden'] ?? 'mas-prestados';

// Categorías de equipo para los filtros
$categoriasEquipo = $pdo->query("SELECT id_categoria, nombre FROM categoria WHERE tipo = 'Equipo' ORDER BY id_categoria ASC")->fetchAll();

// Equipos activos que cumplen los filtros
$where = ["e.visibilidad = 'Activo'"];
$params = [];

if ($busqueda !== '') {
    $where[] = "(e.nombre LIKE :q1 OR e.descripcion LIKE :q2 OR m.nombre LIKE :q3 OR e.codigo LIKE :q4)";
    $like = '%' . $busqueda . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
    $params[':q4'] = $like;
}

if ($catSeleccion > 0) {
    $where[] = "e.id_categoria = :cat";
    $params[':cat'] = $catSeleccion;
}

if ($dispSeleccion === 'disponible') {
    $where[] = "e.estado = 'Disponible'";
} elseif ($dispSeleccion === 'agotado') {
    $where[] = "e.estado = 'Prestado'";
}

$orderBy = ($ordenSeleccion === 'az')
    ? "e.nombre ASC, e.id_equipo ASC"
    : "total_prestamos DESC, e.id_equipo ASC";

// Paginación: total de equipos con los filtros y solo los de la página actual
$stmtTotal = $pdo->prepare("
    SELECT COUNT(*)
    FROM equipo e
    INNER JOIN marca m ON e.id_marca = m.id_marca
    INNER JOIN categoria c ON e.id_categoria = c.id_categoria
    WHERE " . implode(' AND ', $where));
$stmtTotal->execute($params);
$paginacion = calcularPaginacion((int)$stmtTotal->fetchColumn(), EQUIPOS_POR_PAGINA);

$sqlInventario = "
    SELECT
        e.id_equipo,
        e.codigo,
        e.nombre,
        e.descripcion,
        e.ubicacion,
        e.estado,
        m.nombre AS marca,
        c.id_categoria,
        c.nombre AS categoria,
        COUNT(p.id_prestamo) AS total_prestamos
    FROM equipo e
    INNER JOIN marca m ON e.id_marca = m.id_marca
    INNER JOIN categoria c ON e.id_categoria = c.id_categoria
    LEFT JOIN prestamo p ON e.id_equipo = p.id_equipo
    WHERE " . implode(' AND ', $where) . "
    GROUP BY e.id_equipo
    ORDER BY $orderBy
" . limitePagina($paginacion);

$stmtInv = $pdo->prepare($sqlInventario);
$stmtInv->execute($params);
$equipos = $stmtInv->fetchAll();
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Inventario de equipos — Capsule Tech</title>

  <!-- Google Fonts: Inter -->
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet" />

  <!-- Bootstrap 5 CSS -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />

  <!-- Bootstrap Icons -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />

  <!-- Estilos personalizados del Inventario -->
  <link rel="stylesheet" href="styles/inventario.css" />
</head>
<body>

  <!-- ================= NAVBAR SUPERIOR ================= -->
  <header class="main-navbar sticky-top">
    <nav class="navbar navbar-expand-lg py-3">
      <div class="container">
        <a class="navbar-brand d-flex align-items-center gap-3 m-0" href="index.php">
          <img
            src="images/logo.jpeg"
            alt="Logo oficial Capsule Tech"
            width="46"
            height="46"
            class="brand-logo"
          />
          <div>
            <div class="brand-title">Capsule Tech</div>
            <div class="brand-subtitle">Servicios Tecnológicos</div>
          </div>
        </a>

        <button
          class="navbar-toggler border-0 shadow-none"
          type="button"
          data-bs-toggle="collapse"
          data-bs-target="#mainNav"
          aria-controls="mainNav"
          aria-expanded="false"
          aria-label="Abrir menú"
        >
          <i class="bi bi-list fs-2 text-navy"></i>
        </button>

        <div class="collapse navbar-collapse justify-content-end mt-3 mt-lg-0" id="mainNav">
          <ul class="navbar-nav align-items-lg-center gap-1 gap-lg-2">
            <li class="nav-item">
              <a class="nav-link nav-pill-link" href="index.php">Inicio</a>
            </li>
            <li class="nav-item">
              <a class="nav-link nav-pill-link" href="servicios.php">Servicios</a>
            </li>
            <li class="nav-item">
              <a class="nav-link nav-pill-link active" aria-current="page" href="inventario.php">Inventario</a>
            </li>
            <li class="nav-item">
              <a class="nav-link nav-pill-link" href="acerca_de.php">Acerca de</a>
            </li>

            <?php if ($usuario): ?>
              <li class="nav-item dropdown ms-lg-2">
                <a class="nav-link nav-pill-link dropdown-toggle d-flex align-items-center gap-2" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false">
                  <i class="bi bi-person-circle"></i>
                  <span><?= htmlspecialchars(explode(' ', $usuario['nombres'])[0]) ?></span>
                </a>
                <ul class="dropdown-menu dropdown-menu-end border-0 shadow-sm">
                  <li><span class="dropdown-item-text small text-muted"><?= htmlspecialchars($usuario['correo']) ?></span></li>
                  <li><hr class="dropdown-divider"></li>
                  <li><a class="dropdown-item" href="perfil.php"><i class="bi bi-person me-2"></i>Perfil</a></li>
                  <li><a class="dropdown-item" href="mis_solicitudes.php"><i class="bi bi-clipboard-check me-2"></i>Mis solicitudes</a></li>
                  <?php if ($esAdministrador): ?>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item" href="admin/dashboard.php"><i class="bi bi-grid me-2"></i>Panel de administración</a></li>
                  <?php endif; ?>
                  <li><a class="dropdown-item text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Cerrar sesión</a></li>
                </ul>
              </li>
            <?php else: ?>
              <li class="nav-item ms-lg-2">
                <a class="btn btn-card-alt px-3" style="height: 40px;" href="login.php?redirect=inventario.php">Iniciar sesión</a>
              </li>
              <li class="nav-item">
                <a class="btn btn-card-loan px-3" style="height: 40px;" href="crear_cuenta.php">Crear cuenta</a>
              </li>
            <?php endif; ?>
          </ul>
        </div>
      </div>
    </nav>
  </header>

  <main>
    <!-- ================= ENCABEZADO, BUSCADOR Y FILTROS ================= -->
    <section class="pt-4 pb-3 bg-white" aria-labelledby="titulo-inventario">
      <div class="container">

        <h1 id="titulo-inventario" class="page-title">Inventario de equipos</h1>
        <p class="page-subtitle mb-4">Consulta qué equipos, accesorios y artículos están disponibles o en uso</p>

        <!-- Barra de búsqueda -->
        <form action="inventario.php" method="GET" role="search" class="mb-4">
          <?php if ($catSeleccion > 0): ?>
            <input type="hidden" name="categoria" value="<?= $catSeleccion ?>" />
          <?php endif; ?>
          <?php if ($dispSeleccion !== 'todos'): ?>
            <input type="hidden" name="disponibilidad" value="<?= htmlspecialchars($dispSeleccion) ?>" />
          <?php endif; ?>
          <input type="hidden" name="orden" value="<?= htmlspecialchars($ordenSeleccion) ?>" />

          <div class="search-input-wrapper">
            <i class="bi bi-search search-icon"></i>
            <label for="buscador-equipos" class="visually-hidden">Busca un equipo</label>
            <input
              type="search"
              id="buscador-equipos"
              name="q"
              value="<?= htmlspecialchars($busqueda) ?>"
              class="form-control search-input"
              placeholder="Busca un equipo por nombre, marca o código"
            />
          </div>
        </form>

        <!-- Filtro de Categoría desde BD -->
        <div class="mb-3">
          <span class="filter-group-label d-block mb-2">Categoría</span>
          <div class="d-flex flex-wrap gap-2" role="group" aria-label="Categoría">
            <a href="<?= htmlspecialchars(urlFiltro(['categoria' => 0])) ?>" class="filter-pill text-decoration-none <?= $catSeleccion === 0 ? 'active' : '' ?>">
              Todas
            </a>
            <?php foreach ($categoriasEquipo as $cat): ?>
              <a
                href="<?= htmlspecialchars(urlFiltro(['categoria' => (int)$cat['id_categoria']])) ?>"
                class="filter-pill text-decoration-none <?= $catSeleccion === (int)$cat['id_categoria'] ? 'active' : '' ?>"
              >
                <?= htmlspecialchars($cat['nombre']) ?>
              </a>
            <?php endforeach; ?>
          </div>
        </div>

        <!-- Filtros de Disponibilidad y Ordenar por -->
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 pt-1">
          <div>
            <span class="filter-group-label d-block mb-2">Disponibilidad</span>
            <div class="d-flex flex-wrap gap-2" role="group" aria-label="Disponibilidad">
              <a href="<?= htmlspecialchars(urlFiltro(['disponibilidad' => 'todos'])) ?>" class="filter-pill text-decoration-none <?= $dispSeleccion === 'todos' ? 'active' : '' ?>">Todos</a>
              <a href="<?= htmlspecialchars(urlFiltro(['disponibilidad' => 'disponible'])) ?>" class="filter-pill text-decoration-none <?= $dispSeleccion === 'disponible' ? 'active' : '' ?>">Disponible</a>
              <a href="<?= htmlspecialchars(urlFiltro(['disponibilidad' => 'agotado'])) ?>" class="filter-pill text-decoration-none <?= $dispSeleccion === 'agotado' ? 'active' : '' ?>">En uso</a>
            </div>
          </div>

          <div>
            <span class="filter-group-label d-block mb-2">Ordenar por</span>
            <div class="d-flex flex-wrap gap-2" role="group" aria-label="Ordenar por">
              <a href="<?= htmlspecialchars(urlFiltro(['orden' => 'mas-prestados'])) ?>" class="filter-pill text-decoration-none <?= $ordenSeleccion === 'mas-prestados' ? 'active' : '' ?>">Más prestados</a>
              <a href="<?= htmlspecialchars(urlFiltro(['orden' => 'az'])) ?>" class="filter-pill text-decoration-none <?= $ordenSeleccion === 'az' ? 'active' : '' ?>">A–Z</a>
            </div>
          </div>
        </div>
      </div>
    </section>

    <!-- ================= CATÁLOGO DE EQUIPOS (DESDE BASE DE DATOS) ================= -->
    <section class="py-4 bg-white" aria-label="Catálogo de equipos">
      <div class="container">
        <div class="row g-4" id="contenedor-inventario-equipos">
          <?php if (count($equipos) > 0): ?>
            <?php foreach ($equipos as $eq): ?>
              <?php
                $disponible = ($eq['estado'] === 'Disponible');
                $icono = iconoCategoria($eq['categoria']);
                $detalle = trim($eq['marca'] . ($eq['descripcion'] ? ' · ' . $eq['descripcion'] : ' · ' . $eq['codigo']));
              ?>
              <div class="col-sm-6 col-lg-3">
                <article class="equipment-card h-100">
                  <div class="d-flex justify-content-between align-items-center mb-4">
                    <div class="card-icon-box">
                      <i class="bi <?= htmlspecialchars($icono) ?>"></i>
                    </div>
                    <span class="category-pill"><?= htmlspecialchars($eq['categoria']) ?></span>
                  </div>

                  <h3 class="equipment-title"><?= htmlspecialchars($eq['nombre']) ?></h3>
                  <p class="equipment-specs"><?= htmlspecialchars($detalle) ?></p>

                  <!-- Estado del equipo (solo informativo, sin acciones) -->
                  <div class="mt-auto pt-2">
                    <div class="availability-label <?= $disponible ? 'text-available' : 'text-unavailable' ?> mb-2">
                      <?= $disponible ? 'Disponible' : 'En uso' ?> &middot; <?= htmlspecialchars($eq['codigo']) ?>
                    </div>
                    <div class="availability-track">
                      <div class="availability-fill" style="width: <?= $disponible ? '100' : '0' ?>%;"></div>
                    </div>
                  </div>
                </article>
              </div>
            <?php endforeach; ?>
          <?php else: ?>
            <div class="col-12">
              <div class="alert alert-light border text-center py-4">
                No se encontraron equipos con los filtros seleccionados.
                <a href="inventario.php" class="ms-2">Limpiar filtros</a>
              </div>
            </div>
          <?php endif; ?>
        </div>

        <!-- Resumen de conteo y paginación -->
        <?php if ($paginacion['total'] > 0): ?>
          <?php mostrarPaginacionCatalogo($paginacion, 'equipos', fn($pagina) => urlFiltro(['pagina' => $pagina])); ?>
        <?php endif; ?>
      </div>
    </section>
  </main>

  <!-- ================= FOOTER INSTITUCIONAL (MISIÓN Y VISIÓN DESDE BD) ================= -->
  <footer id="footer-institucional" class="main-footer pt-5 pb-4">
    <div class="container">
      <div class="row g-4 pb-4">
        <div class="col-md-6 col-lg-3">
          <div class="d-flex align-items-center gap-2 mb-3">
            <img
              src="images/logo.jpeg"
              alt="Logo oficial Capsule Tech"
              width="38"
              height="38"
              class="brand-logo brand-logo-sm"
            />
            <span class="footer-brand-name">Capsule Tech</span>
          </div>

          <p class="footer-lead mb-2">
            Todo lo que necesitas<br />
            en un solo lugar
          </p>
          <p class="footer-text mb-0">
            Tecnología que conecta a nuestra comunidad.
          </p>
        </div>

        <div class="col-md-6 col-lg-3">
          <h3 class="footer-heading">Nuestra misión</h3>
          <p class="footer-text mb-0">
            <?= htmlspecialchars($empresa['mision'] ?? '') ?>
          </p>
        </div>

        <div class="col-md-6 col-lg-3">
          <h3 class="footer-heading">Nuestra visión</h3>
          <p class="footer-text mb-0">
            <?= htmlspecialchars($empresa['vision'] ?? '') ?>
          </p>
        </div>

        <div class="col-md-6 col-lg-3">
          <h3 class="footer-heading">Contáctanos</h3>
          <p class="footer-text mb-3">
            ¿Tienes una duda?<br />
            Nuestro equipo te acompaña.
          </p>
          <div class="d-flex flex-column gap-2">
            <a href="mailto:<?= htmlspecialchars($empresa['correo_contacto'] ?? 'contacto@techsolutions.com') ?>" class="footer-action-link">
              Enviar una consulta <i class="bi bi-arrow-right ms-1"></i>
            </a>
            <a href="acerca_de.php#preguntas-frecuentes" class="footer-action-link">
              Centro de ayuda <i class="bi bi-arrow-right ms-1"></i>
            </a>
          </div>
        </div>
      </div>

      <div class="footer-bottom pt-3 d-flex flex-column flex-sm-row justify-content-between align-items-center gap-2">
        <span>&copy; 2026 Capsule Tech. Todos los derechos reservados.</span>
        <div class="d-flex align-items-center gap-2">
          <a href="#">Privacidad</a>
          <span>&middot;</span>
          <a href="#">Términos de uso</a>
        </div>
      </div>
    </div>
  </footer>

  <!-- Bootstrap 5 JS -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

</body>
</html>