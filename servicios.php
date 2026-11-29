<?php
// =====================================================================
// SERVICIOS
// Catálogo de servicios con búsqueda, filtro y paginación, y formulario «Solicitar servicio».
// =====================================================================
require_once 'config/conexion.php';
require_once 'includes/paginacion.php';

// Usuario en sesión y datos de la empresa (pie de página)
$usuario = usuarioActual();
$empresa = obtenerDatosEmpresa($pdo);

// Rol con acceso al panel de administración (tabla rol)
const ROL_ADMINISTRADOR = 1;

// Reglas del formulario "Solicitar servicio"
const PRIORIDADES_SERVICIO = ['Baja', 'Media', 'Alta'];
const ARCHIVO_MAX_BYTES    = 10 * 1024 * 1024; // 10 MB
const CARPETA_ADJUNTOS     = 'uploads/servicios/';

// Servicios por página en el catálogo (3 filas de 3 tarjetas)
const SERVICIOS_POR_PAGINA = 9;

// Rol del usuario: el administrador ve además «Panel de administración» en el menú de su nombre
$esAdministrador = $usuario !== null && (int)$usuario['id_rol'] === ROL_ADMINISTRADOR;

// Funciones auxiliares

/**
 * Identifica el tipo real de un archivo leyendo sus primeros bytes.
 * Devuelve la extensión con la que se guardará o null si no es PDF, JPG o PNG.
 */
function detectarTipoArchivo(string $ruta): ?string {
    $inicio = (string)file_get_contents($ruta, false, null, 0, 8);
    if (str_starts_with($inicio, '%PDF-')) {
        return 'pdf';
    }
    if (str_starts_with($inicio, "\xFF\xD8\xFF")) {
        return 'jpg';
    }
    if (str_starts_with($inicio, "\x89PNG\r\n\x1A\n")) {
        return 'png';
    }
    return null;
}

/**
 * Construye una URL de servicios.php conservando los parámetros actuales.
 * Un valor null, '' o 0 quita ese parámetro. "servicio" solo se usa una vez (preseleccionar)
 * y un filtro nuevo regresa a la página 1.
 */
function urlServicios(array $cambios = []): string {
    $query = array_merge($_GET, $cambios);
    unset($query['servicio']);
    if (!array_key_exists('pagina', $cambios) || (int)$cambios['pagina'] <= 1) {
        unset($query['pagina']);
    }
    $query = array_filter($query, fn($valor) => $valor !== null && $valor !== '' && $valor !== 0 && $valor !== '0');
    return 'servicios.php' . ($query ? '?' . http_build_query($query) : '');
}

/**
 * Clase de validación de Bootstrap para un campo con error del servidor.
 */
function claseCampo(array $errores, string $campo): string {
    return isset($errores[$campo]) ? ' is-invalid' : '';
}

// Formulario «Solicitar servicio»: servicios activos para la lista y valores iniciales
// (el seguimiento de las solicitudes está en mis_solicitudes.php)
$mensajeError = '';

$serviciosActivos = $pdo->query("
    SELECT id_servicio, nombre
    FROM servicio
    WHERE estado = 'Activo'
    ORDER BY nombre ASC
")->fetchAll();
$idsServiciosActivos = array_map('intval', array_column($serviciosActivos, 'id_servicio'));

$erroresSolicitud = [];
$valoresSolicitud = [
    'id_servicio'     => '',
    'falla_reportada' => '',
    'equipo_receptor' => '',
    'prioridad'       => 'Media',
];
$abrirModalSolicitud = false;
$pedirArchivoDeNuevo = false;

// Si el archivo supera post_max_size, PHP descarta todo el formulario
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $mensajeError = 'El archivo es demasiado grande. El tamaño máximo permitido es de 10 MB.';
}

// Envío de la solicitud (requiere sesión iniciada)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'solicitar_servicio') {
    if (!$usuario) {
        header('Location: login.php?redirect=servicios.php');
        exit;
    }

    $valoresSolicitud['id_servicio']     = trim($_POST['id_servicio'] ?? '');
    $valoresSolicitud['falla_reportada'] = trim($_POST['falla_reportada'] ?? '');
    $valoresSolicitud['equipo_receptor'] = trim($_POST['equipo_receptor'] ?? '');
    $valoresSolicitud['prioridad']       = $_POST['prioridad'] ?? '';

    // Validación de los campos: servicio del catálogo u "otro" (NULL), descripción, equipo, prioridad y archivo
    $idServicio = null;
    if ($valoresSolicitud['id_servicio'] === '') {
        $erroresSolicitud['id_servicio'] = 'Selecciona el servicio que necesitas.';
    } elseif ($valoresSolicitud['id_servicio'] !== 'otro') {
        $idServicio = (int)$valoresSolicitud['id_servicio'];
        if (!in_array($idServicio, $idsServiciosActivos, true)) {
            $erroresSolicitud['id_servicio'] = 'El servicio seleccionado ya no está disponible. Elige otro.';
        }
    }

    $largoFalla = mb_strlen($valoresSolicitud['falla_reportada'], 'UTF-8');
    if ($largoFalla === 0) {
        $erroresSolicitud['falla_reportada'] = 'Describe el problema para que podamos ayudarte.';
    } elseif ($largoFalla < 10) {
        $erroresSolicitud['falla_reportada'] = 'Agrega más detalle: escribe al menos 10 caracteres.';
    } elseif ($largoFalla > 1000) {
        $erroresSolicitud['falla_reportada'] = 'La descripción no puede superar los 1000 caracteres.';
    }

    $largoEquipo = mb_strlen($valoresSolicitud['equipo_receptor'], 'UTF-8');
    if ($largoEquipo === 0) {
        $erroresSolicitud['equipo_receptor'] = 'Indica el equipo que vamos a revisar.';
    } elseif ($largoEquipo < 3) {
        $erroresSolicitud['equipo_receptor'] = 'Escribe al menos 3 caracteres (por ejemplo, la marca y el modelo).';
    } elseif ($largoEquipo > 100) {
        $erroresSolicitud['equipo_receptor'] = 'El nombre del equipo no puede superar los 100 caracteres.';
    }

    if (!in_array($valoresSolicitud['prioridad'], PRIORIDADES_SERVICIO, true)) {
        $erroresSolicitud['prioridad'] = 'Selecciona la prioridad de tu solicitud.';
        $valoresSolicitud['prioridad'] = 'Media';
    }

    $archivo    = $_FILES['archivo'] ?? null;
    $archivoExt = null;
    if ($archivo && $archivo['error'] !== UPLOAD_ERR_NO_FILE) {
        if (in_array($archivo['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $archivo['size'] > ARCHIVO_MAX_BYTES) {
            $erroresSolicitud['archivo'] = 'El archivo supera el tamaño máximo de 10 MB.';
        } elseif ($archivo['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($archivo['tmp_name'])) {
            $erroresSolicitud['archivo'] = 'No se pudo subir el archivo. Intenta seleccionarlo de nuevo.';
        } else {
            $archivoExt = detectarTipoArchivo($archivo['tmp_name']);
            if ($archivoExt === null) {
                $erroresSolicitud['archivo'] = 'Solo se permiten archivos PDF, JPG o PNG.';
            }
        }
        // El navegador no conserva el archivo si la página se vuelve a mostrar con errores
        if (!empty($erroresSolicitud) && !isset($erroresSolicitud['archivo'])) {
            $pedirArchivoDeNuevo = true;
        }
    }

    // Registro de la orden (folio TKT-AAAA-NNN) y del archivo adjunto
    if (empty($erroresSolicitud)) {
        $rutaArchivoGuardado = null;
        $rutaArchivoBd       = null;

        try {
            if ($archivoExt !== null) {
                $carpeta = __DIR__ . '/' . CARPETA_ADJUNTOS;
                if (!is_dir($carpeta) && !mkdir($carpeta, 0775, true)) {
                    throw new RuntimeException('No se pudo crear la carpeta ' . CARPETA_ADJUNTOS);
                }
                $nombreArchivo       = 'orden_' . bin2hex(random_bytes(8)) . '.' . $archivoExt;
                $rutaArchivoGuardado = $carpeta . $nombreArchivo;
                if (!move_uploaded_file($archivo['tmp_name'], $rutaArchivoGuardado)) {
                    throw new RuntimeException('No se pudo guardar el archivo adjunto.');
                }
                $rutaArchivoBd = CARPETA_ADJUNTOS . $nombreArchivo;
            }

            $pdo->beginTransaction();

            // Folio temporal único mientras se obtiene el id de la orden
            $stmtInsert = $pdo->prepare("
                INSERT INTO orden_servicio (folio, id_cliente, id_servicio, equipo_receptor, falla_reportada, prioridad, archivo_adjunto)
                VALUES (:folio, :id_cliente, :id_servicio, :equipo_receptor, :falla_reportada, :prioridad, :archivo_adjunto)
            ");
            $stmtInsert->execute([
                ':folio'           => 'TMP-' . bin2hex(random_bytes(8)),
                ':id_cliente'      => $usuario['id_usuario'],
                ':id_servicio'     => $idServicio,
                ':equipo_receptor' => $valoresSolicitud['equipo_receptor'],
                ':falla_reportada' => $valoresSolicitud['falla_reportada'],
                ':prioridad'       => $valoresSolicitud['prioridad'],
                ':archivo_adjunto' => $rutaArchivoBd,
            ]);

            // Folio definitivo con el mismo formato que los registros existentes: TKT-AAAA-NNN
            $idOrden = (int)$pdo->lastInsertId();
            $folio   = sprintf('TKT-%s-%03d', date('Y'), $idOrden);
            $stmtFolio = $pdo->prepare("UPDATE orden_servicio SET folio = :folio WHERE id_orden = :id_orden");
            $stmtFolio->execute([':folio' => $folio, ':id_orden' => $idOrden]);

            $pdo->commit();

            $_SESSION['flash_mis_solicitudes'] = "Solicitud de servicio registrada con el folio {$folio}. Aquí puedes darle seguimiento.";
            header('Location: mis_solicitudes.php');
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($rutaArchivoGuardado !== null && is_file($rutaArchivoGuardado)) {
                unlink($rutaArchivoGuardado);
            }
            error_log('servicios.php — error al registrar la solicitud: ' . $e->getMessage());
            $mensajeError = 'No pudimos registrar tu solicitud. Intenta de nuevo en unos minutos.';
            $pedirArchivoDeNuevo = ($archivoExt !== null);
        }
    }

    $abrirModalSolicitud = true;
}

// Abrir el formulario con un servicio ya elegido (por ejemplo, desde el inicio: servicios.php?servicio=2)
$servicioDesdeUrl = (int)($_GET['servicio'] ?? 0);
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $servicioDesdeUrl > 0 && in_array($servicioDesdeUrl, $idsServiciosActivos, true)) {
    if ($usuario) {
        $valoresSolicitud['id_servicio'] = (string)$servicioDesdeUrl;
        $abrirModalSolicitud = true;
    }
}
$abrirModalSesion = (!$usuario && $servicioDesdeUrl > 0);

// Catálogo: búsqueda y filtro por categoría
$busqueda     = trim($_GET['q'] ?? '');
$catSeleccion = (int)($_GET['categoria'] ?? 0);

// Categorías de servicio para los filtros
$categoriasServicio = $pdo->query("SELECT id_categoria, nombre FROM categoria WHERE tipo = 'Servicio' ORDER BY id_categoria ASC")->fetchAll();

// Catálogo de servicios activos con su número de solicitudes
$where  = ["s.estado = 'Activo'"];
$params = [];

if ($busqueda !== '') {
    $where[] = "(s.nombre LIKE :q1 OR s.descripcion LIKE :q2 OR c.nombre LIKE :q3)";
    $like = '%' . $busqueda . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
}

if ($catSeleccion > 0) {
    $where[] = "s.id_categoria = :cat";
    $params[':cat'] = $catSeleccion;
}

// Paginación: total de servicios con los filtros y solo los de la página actual
$stmtTotal = $pdo->prepare("
    SELECT COUNT(*)
    FROM servicio s
    INNER JOIN categoria c ON s.id_categoria = c.id_categoria
    WHERE " . implode(' AND ', $where));
$stmtTotal->execute($params);
$paginacion = calcularPaginacion((int)$stmtTotal->fetchColumn(), SERVICIOS_POR_PAGINA);

$sqlCatalogo = "
    SELECT
        s.id_servicio,
        s.nombre,
        s.descripcion,
        s.precio_estimado,
        c.nombre AS categoria,
        COUNT(o.id_orden) AS total_solicitudes
    FROM servicio s
    INNER JOIN categoria c ON s.id_categoria = c.id_categoria
    LEFT JOIN orden_servicio o ON o.id_servicio = s.id_servicio
    WHERE " . implode(' AND ', $where) . "
    GROUP BY s.id_servicio, s.nombre, s.descripcion, s.precio_estimado, c.nombre
    ORDER BY total_solicitudes DESC, s.id_servicio ASC
" . limitePagina($paginacion);
$stmtCatalogo = $pdo->prepare($sqlCatalogo);
$stmtCatalogo->execute($params);
$servicios = $stmtCatalogo->fetchAll();

// Servicio con más solicitudes (insignia "Más solicitado"), sin importar el filtro aplicado
$idMasSolicitado = $pdo->query("
    SELECT o.id_servicio
    FROM orden_servicio o
    INNER JOIN servicio s ON s.id_servicio = o.id_servicio
    WHERE s.estado = 'Activo'
    GROUP BY o.id_servicio
    ORDER BY COUNT(*) DESC, o.id_servicio ASC
    LIMIT 1
")->fetchColumn();
$idMasSolicitado = ($idMasSolicitado !== false) ? (int)$idMasSolicitado : 0;
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Servicios — Capsule Tech</title>

  <!-- Google Fonts: Inter -->
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet" />

  <!-- Bootstrap 5 CSS -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" />

  <!-- Bootstrap Icons -->
  <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" />

  <!-- Estilos compartidos (navbar, buscador, filtros, tarjetas y footer) -->
  <link rel="stylesheet" href="styles/inventario.css" />
  <!-- Estilos propios de Servicios -->
  <link rel="stylesheet" href="styles/servicios.css" />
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
              <a class="nav-link nav-pill-link active" aria-current="page" href="servicios.php">Servicios</a>
            </li>
            <li class="nav-item">
              <a class="nav-link nav-pill-link" href="inventario.php">Inventario</a>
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
                <a class="btn btn-card-alt px-3" style="height: 40px;" href="login.php?redirect=servicios.php">Iniciar sesión</a>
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
    <section class="pt-4 pb-3 bg-white" aria-labelledby="titulo-servicios">
      <div class="container">
        <?php if ($mensajeError !== ''): ?>
          <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-circle me-1"></i> <?= htmlspecialchars($mensajeError) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Cerrar"></button>
          </div>
        <?php endif; ?>

        <h1 id="titulo-servicios" class="page-title">Servicios</h1>
        <p class="page-subtitle mb-4">Elige lo que necesitas y nosotros lo resolvemos</p>

        <!-- Barra de búsqueda -->
        <form action="servicios.php" method="GET" role="search" class="mb-3">
          <?php if ($catSeleccion > 0): ?>
            <input type="hidden" name="categoria" value="<?= $catSeleccion ?>" />
          <?php endif; ?>

          <div class="search-input-wrapper">
            <i class="bi bi-search search-icon"></i>
            <label for="buscador-servicios" class="visually-hidden">Busca un servicio</label>
            <input
              type="search"
              id="buscador-servicios"
              name="q"
              value="<?= htmlspecialchars($busqueda) ?>"
              class="form-control search-input"
              placeholder="Busca un servicio"
              maxlength="100"
            />
          </div>
        </form>

        <!-- Filtro de Categoría desde BD -->
        <div class="d-flex flex-wrap gap-2" role="group" aria-label="Categoría de servicio">
          <a href="<?= htmlspecialchars(urlServicios(['categoria' => 0])) ?>" class="filter-pill text-decoration-none <?= $catSeleccion === 0 ? 'active' : '' ?>">
            Todos
          </a>
          <?php foreach ($categoriasServicio as $cat): ?>
            <a
              href="<?= htmlspecialchars(urlServicios(['categoria' => (int)$cat['id_categoria']])) ?>"
              class="filter-pill text-decoration-none <?= $catSeleccion === (int)$cat['id_categoria'] ? 'active' : '' ?>"
            >
              <?= htmlspecialchars($cat['nombre']) ?>
            </a>
          <?php endforeach; ?>
        </div>
      </div>
    </section>

    <!-- ================= CATÁLOGO DE SERVICIOS (DESDE BASE DE DATOS) ================= -->
    <section class="py-4 bg-white" aria-label="Catálogo de servicios">
      <div class="container">
        <div class="row g-4" id="contenedor-catalogo-servicios">
          <?php if (count($servicios) > 0): ?>
            <?php foreach ($servicios as $srv): ?>
              <?php $iconoSrv = iconoCategoria($srv['categoria']); ?>
              <div class="col-md-6 col-lg-4">
                <article class="equipment-card service-card h-100">
                  <div class="d-flex justify-content-between align-items-center mb-4">
                    <div class="card-icon-box">
                      <i class="bi <?= htmlspecialchars($iconoSrv) ?>"></i>
                    </div>
                    <?php if ((int)$srv['id_servicio'] === $idMasSolicitado): ?>
                      <span class="category-pill">Más solicitado</span>
                    <?php endif; ?>
                  </div>

                  <h3 class="equipment-title"><?= htmlspecialchars($srv['nombre']) ?></h3>
                  <p class="equipment-specs">
                    <?= htmlspecialchars($srv['descripcion'] ?: 'Servicio tecnológico especializado.') ?>
                  </p>

                  <p class="service-price mt-auto">
                    Precio estimado: <strong>$<?= number_format((float)$srv['precio_estimado'], 2) ?> MXN</strong>
                  </p>

                  <?php if ($usuario): ?>
                    <button
                      type="button"
                      class="btn btn-card-loan w-100"
                      data-bs-toggle="modal"
                      data-bs-target="#modalSolicitarServicio"
                      data-servicio-id="<?= (int)$srv['id_servicio'] ?>"
                    >
                      Solicitar servicio
                    </button>
                  <?php else: ?>
                    <button
                      type="button"
                      class="btn btn-card-loan w-100"
                      data-bs-toggle="modal"
                      data-bs-target="#modalRequiereSesion"
                      data-accion="solicitar el servicio «<?= htmlspecialchars($srv['nombre']) ?>»"
                    >
                      Solicitar servicio
                    </button>
                  <?php endif; ?>
                </article>
              </div>
            <?php endforeach; ?>
          <?php else: ?>
            <div class="col-12">
              <div class="db-card-placeholder gap-2">
                <i class="bi bi-search fs-4"></i>
                <?php if ($busqueda !== ''): ?>
                  <span>No encontramos servicios que coincidan con «<?= htmlspecialchars($busqueda) ?>».</span>
                <?php else: ?>
                  <span>No hay servicios disponibles en esta categoría por el momento.</span>
                <?php endif; ?>
                <a href="servicios.php" class="footer-action-link mt-1">Ver todos los servicios</a>
              </div>
            </div>
          <?php endif; ?>
        </div>

        <!-- Resumen de conteo y paginación -->
        <?php if ($paginacion['total'] > 0): ?>
          <?php mostrarPaginacionCatalogo($paginacion, 'servicios', fn($pagina) => urlServicios(['pagina' => $pagina])); ?>
        <?php endif; ?>
      </div>
    </section>

    <!-- ================= ¿CÓMO FUNCIONA? ================= -->
    <section id="como-funciona" class="py-5 section-tinted" aria-labelledby="titulo-como-funciona">
      <div class="container">
        <h2 id="titulo-como-funciona" class="section-title mb-4">¿Cómo funciona?</h2>

        <div class="how-steps">
          <div class="how-steps-line d-none d-md-block" aria-hidden="true"></div>
          <ol class="row g-4 list-unstyled text-center mb-0">
            <li class="col-md-4">
              <span class="how-step-circle" aria-hidden="true"><i class="bi bi-check-lg"></i></span>
              <h3 class="how-step-title">Solicita</h3>
              <p class="how-step-text">Elige un servicio y cuéntanos qué necesitas.</p>
            </li>
            <li class="col-md-4">
              <span class="how-step-circle" aria-hidden="true"><i class="bi bi-check-lg"></i></span>
              <h3 class="how-step-title">Conecta</h3>
              <p class="how-step-text">Nuestro equipo revisa tu caso y se pone en contacto.</p>
            </li>
            <li class="col-md-4">
              <span class="how-step-circle is-final" aria-hidden="true"><i class="bi bi-check-lg"></i></span>
              <h3 class="how-step-title">Resuelve</h3>
              <p class="how-step-text">Recibe la solución y consulta el seguimiento.</p>
            </li>
          </ol>
        </div>
      </div>
    </section>

    <!-- ================= AYUDA Y CONTACTO ================= -->
    <section class="py-5 bg-white" aria-labelledby="titulo-ayuda">
      <div class="container">
        <div class="help-banner d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
          <div>
            <h2 id="titulo-ayuda" class="help-banner-title">¿No encuentras lo que buscas?</h2>
            <p class="help-banner-text mb-0">Cuéntanos tu caso. Nuestro equipo te ayuda a encontrar una solución.</p>
          </div>
          <?php if ($usuario): ?>
            <button
              type="button"
              class="btn btn-card-loan help-banner-btn flex-shrink-0"
              data-bs-toggle="modal"
              data-bs-target="#modalSolicitarServicio"
              data-servicio-id="otro"
            >
              Contáctanos
            </button>
          <?php else: ?>
            <a href="mailto:<?= htmlspecialchars($empresa['correo_contacto'] ?? 'contacto@techsolutions.com') ?>" class="btn btn-card-loan help-banner-btn flex-shrink-0">
              Contáctanos
            </a>
          <?php endif; ?>
        </div>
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
            <a href="#como-funciona" class="footer-action-link">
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

  <!-- ================= MODAL 1: REQUIERE INICIAR SESIÓN (VISITANTE) ================= -->
  <div class="modal fade" id="modalRequiereSesion" tabindex="-1" aria-labelledby="modalRequiereSesionLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content border-0 shadow" style="border-radius: 16px;">
        <div class="modal-header border-bottom-0 pb-0 pt-4 px-4">
          <div class="d-flex align-items-center gap-3">
            <div class="card-icon-box">
              <i class="bi bi-shield-lock"></i>
            </div>
            <div>
              <h5 class="modal-title fw-bold" id="modalRequiereSesionLabel" style="color: #153352;">
                Inicia sesión para solicitar
              </h5>
              <span class="small text-muted">Se requiere una cuenta activa</span>
            </div>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>

        <div class="modal-body px-4 py-3">
          <p class="mb-0" style="color: #3d5d80; font-size: 0.94rem;" id="mensajeModalSesion">
            Para solicitar un servicio debes iniciar sesión. Si aún no tienes cuenta, créala en un momento.
          </p>
        </div>

        <div class="modal-footer border-top-0 px-4 pb-4 pt-2 d-flex flex-column flex-sm-row gap-2">
          <a href="crear_cuenta.php" class="btn btn-card-alt flex-fill">
            Crear cuenta
          </a>
          <a href="login.php?redirect=servicios.php" class="btn btn-card-loan flex-fill">
            Iniciar sesión
          </a>
        </div>
      </div>
    </div>
  </div>


  <!-- ================= MODAL 2: SOLICITAR SERVICIO (CLIENTE LOGUEADO) ================= -->
  <?php if ($usuario): ?>
  <div class="modal fade modal-servicio" id="modalSolicitarServicio" tabindex="-1" aria-labelledby="modalSolicitarServicioLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
      <form
        id="formSolicitarServicio"
        action="servicios.php"
        method="POST"
        enctype="multipart/form-data"
        class="modal-content service-modal border-0 shadow"
        novalidate
      >
        <input type="hidden" name="accion" value="solicitar_servicio" />
        <input type="hidden" name="MAX_FILE_SIZE" value="<?= ARCHIVO_MAX_BYTES ?>" />

        <div class="modal-header service-modal-header">
          <div>
            <h5 class="modal-title service-modal-title" id="modalSolicitarServicioLabel">Solicitar servicio</h5>
            <p class="service-modal-subtitle mb-0">Cuéntanos qué sucede para poder ayudarte.</p>
          </div>
          <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Cerrar"></button>
        </div>

        <div class="modal-body service-modal-body">
          <!-- Servicio seleccionado -->
          <div class="mb-3">
            <label for="id_servicio" class="form-label service-label">Servicio seleccionado</label>
            <select
              id="id_servicio"
              name="id_servicio"
              class="form-select service-input<?= claseCampo($erroresSolicitud, 'id_servicio') ?>"
              aria-describedby="error-id_servicio"
              required
            >
              <option value="" <?= $valoresSolicitud['id_servicio'] === '' ? 'selected' : '' ?>>Selecciona un servicio</option>
              <?php foreach ($serviciosActivos as $opcion): ?>
                <option
                  value="<?= (int)$opcion['id_servicio'] ?>"
                  <?= $valoresSolicitud['id_servicio'] === (string)$opcion['id_servicio'] ? 'selected' : '' ?>
                >
                  <?= htmlspecialchars($opcion['nombre']) ?>
                </option>
              <?php endforeach; ?>
              <option value="otro" <?= $valoresSolicitud['id_servicio'] === 'otro' ? 'selected' : '' ?>>Otro / no estoy seguro</option>
            </select>
            <div class="invalid-feedback" id="error-id_servicio">
              <?= htmlspecialchars($erroresSolicitud['id_servicio'] ?? 'Selecciona el servicio que necesitas.') ?>
            </div>
          </div>

          <!-- Descripción del problema -->
          <div class="mb-3">
            <label for="falla_reportada" class="form-label service-label">Descripción del problema</label>
            <textarea
              id="falla_reportada"
              name="falla_reportada"
              class="form-control service-input<?= claseCampo($erroresSolicitud, 'falla_reportada') ?>"
              rows="3"
              minlength="10"
              maxlength="1000"
              placeholder="Ej. Mi laptop se calienta y el ventilador hace mucho ruido. Necesito una revisión y limpieza del equipo."
              aria-describedby="error-falla_reportada contador-falla"
              required
            ><?= htmlspecialchars($valoresSolicitud['falla_reportada']) ?></textarea>
            <div class="invalid-feedback" id="error-falla_reportada">
              <?= htmlspecialchars($erroresSolicitud['falla_reportada'] ?? 'Describe el problema para que podamos ayudarte.') ?>
            </div>
            <div class="form-counter" id="contador-falla">0 / 1000</div>
          </div>

          <!-- Equipo -->
          <div class="mb-3">
            <label for="equipo_receptor" class="form-label service-label">Equipo</label>
            <input
              type="text"
              id="equipo_receptor"
              name="equipo_receptor"
              class="form-control service-input<?= claseCampo($erroresSolicitud, 'equipo_receptor') ?>"
              minlength="3"
              maxlength="100"
              value="<?= htmlspecialchars($valoresSolicitud['equipo_receptor']) ?>"
              placeholder="Ej. Laptop Dell Latitude 5420 o CT-EQ-0248"
              aria-describedby="ayuda-equipo error-equipo_receptor"
              autocomplete="off"
              required
            />
            <div class="form-text service-help" id="ayuda-equipo">Marca y modelo de tu equipo, o su número de inventario si pertenece a la institución.</div>
            <div class="invalid-feedback" id="error-equipo_receptor">
              <?= htmlspecialchars($erroresSolicitud['equipo_receptor'] ?? 'Indica el equipo que vamos a revisar.') ?>
            </div>
          </div>

          <!-- Adjuntar archivo (opcional) -->
          <div class="mb-3 position-relative">
            <span class="form-label service-label d-block">Adjuntar archivo <span class="fw-normal text-muted">(opcional)</span></span>
            <input
              type="file"
              id="archivo"
              name="archivo"
              class="file-input-hidden<?= claseCampo($erroresSolicitud, 'archivo') ?>"
              accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"
              aria-describedby="ayuda-archivo error-archivo"
            />
            <label for="archivo" class="file-drop" id="zonaArchivo">
              <i class="bi bi-upload file-drop-icon" aria-hidden="true"></i>
              <span class="d-flex flex-column min-w-0">
                <span class="file-drop-title" id="archivoNombre">Seleccionar archivo</span>
                <span class="file-drop-hint" id="ayuda-archivo">PDF, JPG o PNG · Máximo 10 MB · También puedes arrastrarlo aquí</span>
              </span>
            </label>
            <button type="button" class="btn btn-link file-remove-btn d-none" id="quitarArchivo">
              <i class="bi bi-x-circle me-1"></i>Quitar archivo
            </button>
            <div class="invalid-feedback" id="error-archivo">
              <?= htmlspecialchars($erroresSolicitud['archivo'] ?? 'Solo se permiten archivos PDF, JPG o PNG de máximo 10 MB.') ?>
            </div>
            <?php if ($pedirArchivoDeNuevo): ?>
              <div class="form-text text-warning-emphasis" id="avisoArchivo">
                <i class="bi bi-info-circle me-1"></i>Vuelve a seleccionar tu archivo antes de enviar.
              </div>
            <?php endif; ?>
          </div>

          <!-- Prioridad -->
          <fieldset class="mb-1">
            <legend class="form-label service-label mb-2">Prioridad</legend>
            <div class="row g-2 priority-group<?= claseCampo($erroresSolicitud, 'prioridad') ?>" role="radiogroup">
              <?php foreach (PRIORIDADES_SERVICIO as $prioridad): ?>
                <div class="col-4">
                  <input
                    type="radio"
                    class="btn-check"
                    name="prioridad"
                    id="prioridad<?= $prioridad ?>"
                    value="<?= $prioridad ?>"
                    autocomplete="off"
                    <?= $valoresSolicitud['prioridad'] === $prioridad ? 'checked' : '' ?>
                    required
                  />
                  <label class="btn priority-option w-100" for="prioridad<?= $prioridad ?>"><?= $prioridad ?></label>
                </div>
              <?php endforeach; ?>
            </div>
            <?php if (isset($erroresSolicitud['prioridad'])): ?>
              <div class="invalid-feedback d-block"><?= htmlspecialchars($erroresSolicitud['prioridad']) ?></div>
            <?php endif; ?>
            <p class="priority-hint mb-0" id="prioridadAyuda" aria-live="polite"></p>
          </fieldset>
        </div>

        <div class="modal-footer service-modal-footer">
          <button type="button" class="btn btn-card-alt modal-btn-cancel" data-bs-dismiss="modal">Cancelar</button>
          <button type="submit" class="btn btn-card-loan modal-btn-submit" id="botonEnviarSolicitud">
            <span class="spinner-border spinner-border-sm me-2 d-none" role="status" aria-hidden="true"></span>
            <span class="texto-boton">Enviar solicitud</span>
          </button>
        </div>
      </form>
    </div>
  </div>
  <?php endif; ?>

  <!-- Bootstrap 5 JS -->
  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

  <script>
    // Modal para visitantes
    const modalSesion = document.getElementById('modalRequiereSesion');
    if (modalSesion) {
      modalSesion.addEventListener('show.bs.modal', event => {
        const trigger = event.relatedTarget;
        const accion = trigger ? trigger.getAttribute('data-accion') : null;
        const texto = document.getElementById('mensajeModalSesion');
        if (accion && texto) {
          texto.textContent = `Para ${accion} debes iniciar sesión con tu cuenta. Si aún no tienes cuenta, créala en segundos.`;
        }
      });

      <?php if ($abrirModalSesion): ?>
      bootstrap.Modal.getOrCreateInstance(modalSesion).show();
      <?php endif; ?>
    }

    // Formulario "Solicitar servicio" (usuarios logueados)
    const modalServicio = document.getElementById('modalSolicitarServicio');
    const formServicio = document.getElementById('formSolicitarServicio');
    if (modalServicio && formServicio) {
      const TAMANO_MAXIMO = <?= ARCHIVO_MAX_BYTES ?>;
      const EXTENSIONES_PERMITIDAS = ['pdf', 'jpg', 'jpeg', 'png'];
      const AYUDA_PRIORIDAD = {
        Baja: 'Baja: el problema no te impide usar el equipo.',
        Media: 'Media: el problema afecta el uso habitual del equipo.',
        Alta: 'Alta: no puedes usar el equipo o necesitas la solución con urgencia.'
      };

      const campoServicio = document.getElementById('id_servicio');
      const campoFalla = document.getElementById('falla_reportada');
      const campoEquipo = document.getElementById('equipo_receptor');
      const campoArchivo = document.getElementById('archivo');
      const zonaArchivo = document.getElementById('zonaArchivo');
      const nombreArchivo = document.getElementById('archivoNombre');
      const quitarArchivo = document.getElementById('quitarArchivo');
      const contadorFalla = document.getElementById('contador-falla');
      const ayudaPrioridad = document.getElementById('prioridadAyuda');
      const botonEnviar = document.getElementById('botonEnviarSolicitud');

      // Reglas de validación: devuelven el mensaje de error o '' si el campo es válido
      const reglas = {
        id_servicio: campo => campo.value === '' ? 'Selecciona el servicio que necesitas.' : '',
        falla_reportada: campo => {
          const largo = campo.value.trim().length;
          if (largo === 0) return 'Describe el problema para que podamos ayudarte.';
          if (largo < 10) return `Agrega más detalle: escribe al menos 10 caracteres (llevas ${largo}).`;
          if (largo > 1000) return 'La descripción no puede superar los 1000 caracteres.';
          return '';
        },
        equipo_receptor: campo => {
          const largo = campo.value.trim().length;
          if (largo === 0) return 'Indica el equipo que vamos a revisar.';
          if (largo < 3) return 'Escribe al menos 3 caracteres (por ejemplo, la marca y el modelo).';
          if (largo > 100) return 'El nombre del equipo no puede superar los 100 caracteres.';
          return '';
        },
        archivo: campo => {
          if (campo.files.length === 0) return '';
          const archivo = campo.files[0];
          const extension = archivo.name.split('.').pop().toLowerCase();
          if (!EXTENSIONES_PERMITIDAS.includes(extension)) return 'Solo se permiten archivos PDF, JPG o PNG.';
          if (archivo.size > TAMANO_MAXIMO) return `El archivo pesa ${(archivo.size / 1048576).toFixed(1)} MB; el máximo es 10 MB.`;
          return '';
        }
      };
      const campos = [campoServicio, campoFalla, campoEquipo, campoArchivo];

      function validarCampo(campo) {
        const mensaje = reglas[campo.name](campo);
        campo.setCustomValidity(mensaje);
        const feedback = document.getElementById('error-' + campo.name);
        if (feedback && mensaje) feedback.textContent = mensaje;

        const tieneValor = campo.type === 'file' ? campo.files.length > 0 : campo.value.trim() !== '';
        campo.classList.toggle('is-invalid', mensaje !== '');
        campo.classList.toggle('is-valid', mensaje === '' && tieneValor);
        return mensaje === '';
      }

      campos.forEach(campo => {
        const evento = (campo.tagName === 'SELECT' || campo.type === 'file') ? 'change' : 'input';
        campo.addEventListener(evento, () => {
          if (campo.dataset.tocado === '1' || campo.classList.contains('is-invalid')) validarCampo(campo);
        });
        campo.addEventListener('blur', () => {
          campo.dataset.tocado = '1';
          validarCampo(campo);
        });
      });

      // Contador de caracteres de la descripción
      function actualizarContador() {
        contadorFalla.textContent = `${campoFalla.value.length} / 1000`;
      }
      campoFalla.addEventListener('input', actualizarContador);
      actualizarContador();

      // Texto de ayuda según la prioridad elegida
      function actualizarAyudaPrioridad() {
        const elegida = formServicio.querySelector('input[name="prioridad"]:checked');
        ayudaPrioridad.textContent = elegida ? AYUDA_PRIORIDAD[elegida.value] : '';
      }
      formServicio.querySelectorAll('input[name="prioridad"]').forEach(opcion => {
        opcion.addEventListener('change', actualizarAyudaPrioridad);
      });
      actualizarAyudaPrioridad();

      // Archivo: mostrar nombre, quitar y arrastrar y soltar
      function actualizarArchivo() {
        const aviso = document.getElementById('avisoArchivo');
        if (campoArchivo.files.length > 0) {
          const archivo = campoArchivo.files[0];
          const tamano = archivo.size < 1048576
            ? `${Math.max(1, Math.round(archivo.size / 1024))} KB`
            : `${(archivo.size / 1048576).toFixed(1)} MB`;
          nombreArchivo.textContent = `${archivo.name} (${tamano})`;
          quitarArchivo.classList.remove('d-none');
          if (aviso) aviso.remove();
        } else {
          nombreArchivo.textContent = 'Seleccionar archivo';
          quitarArchivo.classList.add('d-none');
        }
        campoArchivo.dataset.tocado = '1';
        validarCampo(campoArchivo);
      }
      campoArchivo.addEventListener('change', actualizarArchivo);

      quitarArchivo.addEventListener('click', () => {
        campoArchivo.value = '';
        actualizarArchivo();
        campoArchivo.classList.remove('is-valid');
      });

      ['dragenter', 'dragover'].forEach(tipo => {
        zonaArchivo.addEventListener(tipo, evento => {
          evento.preventDefault();
          zonaArchivo.classList.add('is-dragover');
        });
      });
      ['dragleave', 'drop'].forEach(tipo => {
        zonaArchivo.addEventListener(tipo, evento => {
          evento.preventDefault();
          zonaArchivo.classList.remove('is-dragover');
        });
      });
      zonaArchivo.addEventListener('drop', evento => {
        if (!evento.dataTransfer || evento.dataTransfer.files.length === 0) return;
        const transferencia = new DataTransfer();
        transferencia.items.add(evento.dataTransfer.files[0]);
        campoArchivo.files = transferencia.files;
        actualizarArchivo();
      });

      // Preseleccionar el servicio de la tarjeta que abrió el formulario
      modalServicio.addEventListener('show.bs.modal', event => {
        const trigger = event.relatedTarget;
        const idServicio = trigger ? trigger.getAttribute('data-servicio-id') : null;
        if (idServicio) {
          campoServicio.value = idServicio;
          if (campoServicio.dataset.tocado === '1' || campoServicio.classList.contains('is-invalid')) {
            validarCampo(campoServicio);
          }
        }
      });

      // Mantener el foco en el campo al hacer clic en "Enviar" (evita que el botón se mueva y el clic se pierda)
      botonEnviar.addEventListener('mousedown', event => event.preventDefault());

      // Validar todo antes de enviar y evitar doble envío
      formServicio.addEventListener('submit', event => {
        let primerInvalido = null;
        campos.forEach(campo => {
          campo.dataset.tocado = '1';
          if (!validarCampo(campo) && !primerInvalido) primerInvalido = campo;
        });

        if (primerInvalido) {
          event.preventDefault();
          event.stopPropagation();
          primerInvalido.focus();
          return;
        }

        botonEnviar.disabled = true;
        botonEnviar.querySelector('.spinner-border').classList.remove('d-none');
        botonEnviar.querySelector('.texto-boton').textContent = 'Enviando…';
      });

      <?php if ($abrirModalSolicitud): ?>
      bootstrap.Modal.getOrCreateInstance(modalServicio).show();
      <?php endif; ?>
    }
  </script>
</body>
</html>
