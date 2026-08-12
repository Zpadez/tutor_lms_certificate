<?php
/**
 * Plugin Name: Tutor Certificate PDF Generator (Admin)
 * Description: Genera el certificado real de TutorLMS (detecta la URL y las plantillas automaticamente) como PDF server-side con dompdf, desde el administrador de WordPress. Permite descargarlo o enviarlo por correo al alumno, sin configurar URLs a mano.
 * Version: 1.4.1
 * Author: Tony
 * Text Domain: tutor-cert-pdf
 *
 * REQUIERE: dompdf instalado vía Composer dentro de esta carpeta del plugin.
 *   cd wp-content/plugins/tutor-certificate-pdf-generator
 *   composer require dompdf/dompdf
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Seguridad: no acceso directo.
}

define( 'TCP_PDF_VERSION', '1.4.1' );
define( 'TCP_PDF_DIR', plugin_dir_path( __FILE__ ) );
define( 'TCP_PDF_OPTION_KEY', 'tcp_pdf_settings' );

/**
 * Autoload de dompdf (instalado vía composer).
 */
add_action( 'plugins_loaded', function () {
    $autoload = TCP_PDF_DIR . 'vendor/autoload.php';
    if ( file_exists( $autoload ) ) {
        require_once $autoload;
    }
} );

/**
 * =========================================================================
 * 1) PANTALLA DE AJUSTES
 * =========================================================================
 */
add_action( 'admin_menu', function () {
    add_menu_page(
        'Certificados PDF',
        'Certificados PDF',
        'manage_options',
        'tcp-pdf-generator',
        'tcp_pdf_render_generator_page',
        'dashicons-awards',
        58
    );
    add_submenu_page(
        'tcp-pdf-generator',
        'Ajustes de Certificados PDF',
        'Ajustes',
        'manage_options',
        'tcp-pdf-settings',
        'tcp_pdf_render_settings_page'
    );
    add_submenu_page(
        'tcp-pdf-generator',
        'Diagnóstico — Certificados PDF',
        'Diagnóstico',
        'manage_options',
        'tcp-pdf-diagnostics',
        'tcp_pdf_render_diagnostics_page'
    );
} );

function tcp_pdf_get_settings() {
    $defaults = array(
        'url_template'          => '',
        'css_selector'          => '#tutor-certificate, .tutor-certificate, .tutor-certificate-template, .tutor-certificate-wrapper',
        'paper_size'            => 'A4',
        'orientation'           => 'landscape',
        'post_type_certificates'=> 'tutor_certificate', // valor por defecto; confírmalo con el detector en Ajustes
        'available_templates'   => '', // plantillas adicionales/predeterminadas que no viven como post (ID|Nombre)
        'email_subject'         => 'Tu certificado — {course_title}',
        'email_body'            => 'Hola {student_name},\n\n¡Felicidades por completar el curso "{course_title}"! Adjunto encontrarás tu certificado en PDF.\n\nSaludos.',
    );
    return wp_parse_args( get_option( TCP_PDF_OPTION_KEY, array() ), $defaults );
}

/**
 * Convierte el textarea "ID|Nombre" (una línea por plantilla) en un array
 * asociativo. Útil para plantillas que no aparecen como post en la base de
 * datos (por ejemplo algunas predeterminadas empaquetadas dentro del propio
 * plugin de TutorLMS).
 */
function tcp_pdf_parse_templates( $raw ) {
    $templates = array();
    $lines = array_filter( array_map( 'trim', explode( "\n", (string) $raw ) ) );
    foreach ( $lines as $line ) {
        $parts = array_map( 'trim', explode( '|', $line, 2 ) );
        if ( count( $parts ) === 2 && $parts[0] !== '' ) {
            $templates[ $parts[0] ] = $parts[1];
        }
    }
    return $templates;
}

/**
 * Busca en wp_posts qué post types existentes parecen ser de certificados
 * (coinciden con "certificat" en el nombre), junto con cuántos registros
 * tiene cada uno. Esto es solo un DIAGNÓSTICO para que confirmes en Ajustes
 * cuál es el post type real que usa el Certificate Builder en tu instalación
 * — TutorLMS no documenta públicamente ese nombre y puede variar según
 * versión, así que no lo asumimos a ciegas.
 */
function tcp_pdf_detect_certificate_post_types() {
    global $wpdb;
    $results = $wpdb->get_results(
        "SELECT post_type, COUNT(*) as total FROM {$wpdb->posts}
         WHERE post_type LIKE '%certificat%'
         GROUP BY post_type
         ORDER BY total DESC"
    );
    return $results ? $results : array();
}

/**
 * Trae las plantillas reales del Certificate Builder consultando el post
 * type configurado en Ajustes. Devuelve un array [ID => Nombre].
 */
function tcp_pdf_get_builder_templates() {
    $settings = tcp_pdf_get_settings();
    $post_type = trim( $settings['post_type_certificates'] );
    if ( empty( $post_type ) || ! post_type_exists( $post_type ) ) {
        return array();
    }

    $posts = get_posts( array(
        'post_type'      => $post_type,
        'post_status'    => 'any',
        'posts_per_page' => -1,
        'orderby'        => 'title',
        'order'          => 'ASC',
    ) );

    $templates = array();
    foreach ( $posts as $p ) {
        $label = $p->post_title !== '' ? $p->post_title : ( 'Plantilla #' . $p->ID );
        $templates[ $p->ID ] = $label;
    }
    return $templates;
}

/**
 * Combina las plantillas detectadas automáticamente (Certificate Builder)
 * con las agregadas manualmente en Ajustes (para predeterminadas u otros
 * casos que no vivan como post).
 */
function tcp_pdf_get_all_templates() {
    $settings = tcp_pdf_get_settings();
    $auto   = tcp_pdf_get_builder_templates();
    $manual = tcp_pdf_parse_templates( $settings['available_templates'] );
    return $auto + $manual; // los automáticos tienen prioridad si hay IDs repetidos
}

function tcp_pdf_render_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;

    if ( isset( $_POST['tcp_pdf_save_settings'] ) && check_admin_referer( 'tcp_pdf_settings_nonce' ) ) {
        $settings = array(
            'url_template'           => esc_url_raw( trim( $_POST['url_template'] ) ),
            'css_selector'           => sanitize_text_field( $_POST['css_selector'] ),
            'paper_size'             => sanitize_text_field( $_POST['paper_size'] ),
            'orientation'            => sanitize_text_field( $_POST['orientation'] ),
            'post_type_certificates' => sanitize_key( $_POST['post_type_certificates'] ),
            'available_templates'    => sanitize_textarea_field( $_POST['available_templates'] ),
            'email_subject'          => sanitize_text_field( $_POST['email_subject'] ),
            'email_body'             => sanitize_textarea_field( $_POST['email_body'] ),
        );
        update_option( TCP_PDF_OPTION_KEY, $settings );
        echo '<div class="updated"><p>Ajustes guardados.</p></div>';
    }

    $s = tcp_pdf_get_settings();
    $detected = tcp_pdf_detect_certificate_post_types();
    ?>
    <div class="wrap">
        <h1>Ajustes — Certificados PDF</h1>

        <h2 class="title">1. Confirma de dónde vienen tus plantillas</h2>
        <?php if ( empty( $detected ) ) : ?>
            <div class="notice notice-warning inline"><p>
                No se encontró ningún post type que contenga "certificat" en tu base de datos.
                Es posible que el Certificate Builder no esté activo, o que guarde las plantillas con otro nombre.
                Puedes seguir usando el campo "Plantillas adicionales" más abajo para agregarlas a mano.
            </p></div>
        <?php else : ?>
            <table class="widefat striped" style="max-width:600px;">
                <thead><tr><th>Post type encontrado</th><th>Cantidad de plantillas</th></tr></thead>
                <tbody>
                <?php foreach ( $detected as $row ) : ?>
                    <tr>
                        <td><code><?php echo esc_html( $row->post_type ); ?></code></td>
                        <td><?php echo intval( $row->total ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="description">
                Copia el post type que tenga tus plantillas (normalmente el que tenga el número correcto de
                certificados que has creado) y pégalo en el campo "Post type de certificados" abajo. Guarda los
                ajustes y ve a la página principal del plugin — el menú de plantillas se llenará automáticamente
                con los nombres reales de tu Certificate Builder.
            </p>
        <?php endif; ?>

        <form method="post">
            <?php wp_nonce_field( 'tcp_pdf_settings_nonce' ); ?>
            <h2 class="title">2. Origen del certificado</h2>
            <table class="form-table">
                <tr>
                    <th><label for="post_type_certificates">Post type de certificados</label></th>
                    <td>
                        <input type="text" name="post_type_certificates" id="post_type_certificates" class="regular-text code"
                               value="<?php echo esc_attr( $s['post_type_certificates'] ); ?>" />
                        <p class="description">El post type detectado arriba que corresponde a tus plantillas del Certificate Builder.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="url_template">URL manual del certificado (opcional / avanzado)</label></th>
                    <td>
                        <input type="text" name="url_template" id="url_template" class="large-text code"
                               value="<?php echo esc_attr( $s['url_template'] ); ?>"
                               placeholder="https://tusitio.com/certificate/{course_id}/?user_id={user_id}" />
                        <p class="description">
                            <strong>Normalmente no necesitas llenar esto.</strong> Por defecto el plugin encuentra la URL del
                            certificado solo, navegando el panel del alumno igual que lo haría su navegador. Usa este campo
                            únicamente si el detector automático falla en tu instalación: pega aquí la URL real (view-source
                            o clic derecho → Copiar enlace en el botón "Ver certificado" del panel de un alumno de prueba) y
                            reemplaza el ID del curso por <code>{course_id}</code> y el del alumno por <code>{user_id}</code>.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th><label for="css_selector">Selector CSS del certificado</label></th>
                    <td>
                        <input type="text" name="css_selector" id="css_selector" class="large-text code"
                               value="<?php echo esc_attr( $s['css_selector'] ); ?>" />
                        <p class="description">Puedes poner varios separados por coma; se usará el primero que exista en la página.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="available_templates">Plantillas adicionales (manual)</label></th>
                    <td>
                        <textarea name="available_templates" id="available_templates" rows="4" class="large-text code"
                                  placeholder="101|Predeterminada — Clásica&#10;102|Predeterminada — Moderna"><?php echo esc_textarea( $s['available_templates'] ); ?></textarea>
                        <p class="description">
                            Opcional. Una plantilla por línea, formato <code>ID|Nombre a mostrar</code>. Úsalo solo para plantillas que
                            <strong>no</strong> aparezcan automáticamente en el menú (por ejemplo, algunas predeterminadas empaquetadas
                            dentro del propio TutorLMS que no viven como post en tu base de datos). Las personalizadas del Certificate
                            Builder normalmente ya se detectan solas una vez que confirmas el "post type" arriba.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th><label for="paper_size">Tamaño de papel</label></th>
                    <td>
                        <select name="paper_size" id="paper_size">
                            <?php foreach ( array( 'A4', 'Letter', 'Legal' ) as $ps ) : ?>
                                <option value="<?php echo esc_attr( $ps ); ?>" <?php selected( $s['paper_size'], $ps ); ?>><?php echo $ps; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><label for="orientation">Orientación</label></th>
                    <td>
                        <select name="orientation" id="orientation">
                            <option value="landscape" <?php selected( $s['orientation'], 'landscape' ); ?>>Horizontal</option>
                            <option value="portrait" <?php selected( $s['orientation'], 'portrait' ); ?>>Vertical</option>
                        </select>
                    </td>
                </tr>
            </table>

            <h2 class="title">Correo al enviar el certificado</h2>
            <table class="form-table">
                <tr>
                    <th><label for="email_subject">Asunto</label></th>
                    <td>
                        <input type="text" name="email_subject" id="email_subject" class="large-text"
                               value="<?php echo esc_attr( $s['email_subject'] ); ?>" />
                        <p class="description">Placeholders disponibles: <code>{student_name}</code>, <code>{course_title}</code></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="email_body">Mensaje</label></th>
                    <td>
                        <textarea name="email_body" id="email_body" rows="6" class="large-text"><?php echo esc_textarea( $s['email_body'] ); ?></textarea>
                        <p class="description">Mismos placeholders que el asunto.</p>
                    </td>
                </tr>
            </table>

            <?php submit_button( 'Guardar ajustes', 'primary', 'tcp_pdf_save_settings' ); ?>
        </form>
    </div>
    <?php
}

/**
 * =========================================================================
 * 2) PANTALLA PRINCIPAL: elegir plantilla + curso + alumno
 * =========================================================================
 */
function tcp_pdf_render_generator_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;

    $settings = tcp_pdf_get_settings();

    if ( isset( $_GET['tcp_notice'] ) ) {
        $notice = sanitize_text_field( $_GET['tcp_notice'] );
        if ( $notice === 'email_sent' ) {
            echo '<div class="notice notice-success is-dismissible"><p>Certificado enviado por correo.</p></div>';
        } elseif ( $notice === 'email_failed' ) {
            echo '<div class="notice notice-error is-dismissible"><p>No se pudo enviar el correo. Revisa la configuración de correo del sitio (SMTP).</p></div>';
        }
    }

    $templates = tcp_pdf_get_all_templates();

    $courses = get_posts( array(
        'post_type'      => 'courses',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'orderby'        => 'title',
        'order'          => 'ASC',
    ) );

    $selected_template = isset( $_GET['template_id'] ) ? sanitize_text_field( $_GET['template_id'] ) : '';
    $selected_course    = isset( $_GET['course_id'] ) ? intval( $_GET['course_id'] ) : 0;
    ?>
    <div class="wrap">
        <h1>Generar certificado en PDF</h1>
        <p>Elige la plantilla (opcional), el curso y descarga o envía el certificado en PDF con el diseño real ya configurado en TutorLMS.</p>

        <form method="get">
            <input type="hidden" name="page" value="tcp-pdf-generator" />
            <table class="form-table" style="max-width:700px;">
                <tr>
                    <th style="width:160px;"><label for="template_id">Plantilla</label></th>
                    <td>
                        <select name="template_id" id="template_id">
                            <option value="">— Usar la plantilla asignada al curso —</option>
                            <?php foreach ( $templates as $tid => $tname ) : ?>
                                <option value="<?php echo esc_attr( $tid ); ?>" <?php selected( $selected_template, (string) $tid ); ?>>
                                    <?php echo esc_html( $tname ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <?php if ( empty( $templates ) ) : ?>
                            <p class="description">No se detectaron plantillas todavía. Ve a <strong>Ajustes</strong> y confirma el "post type de certificados" con el detector automático.</p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th><label for="course_id">Curso</label></th>
                    <td>
                        <select name="course_id" id="course_id">
                            <option value="">— Selecciona un curso —</option>
                            <?php foreach ( $courses as $course ) : ?>
                                <option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $selected_course, $course->ID ); ?>>
                                    <?php echo esc_html( $course->post_title ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="submit" class="button">Ver alumnos</button>
                    </td>
                </tr>
            </table>
        </form>

        <?php
        if ( $selected_course ) {
            $students = tcp_pdf_get_enrolled_students( $selected_course );

            if ( empty( $students ) ) {
                echo '<p>No se encontraron alumnos inscritos en este curso.</p>';
            } else {
                echo '<table class="widefat striped" style="margin-top:20px;max-width:900px;">';
                echo '<thead><tr><th>Alumno</th><th>Email</th><th style="width:320px;">Acciones</th></tr></thead><tbody>';
                foreach ( $students as $student ) {
                    $common_args = array(
                        'course_id'   => $selected_course,
                        'user_id'     => $student->ID,
                        'template_id' => $selected_template,
                    );

                    $download_url = wp_nonce_url(
                        add_query_arg( array_merge( array( 'action' => 'tcp_generate_certificate' ), $common_args ), admin_url( 'admin-post.php' ) ),
                        'tcp_certificate_' . $student->ID . '_' . $selected_course
                    );
                    $email_url = wp_nonce_url(
                        add_query_arg( array_merge( array( 'action' => 'tcp_email_certificate' ), $common_args ), admin_url( 'admin-post.php' ) ),
                        'tcp_certificate_' . $student->ID . '_' . $selected_course
                    );

                    echo '<tr>';
                    echo '<td>' . esc_html( $student->display_name ) . '</td>';
                    echo '<td>' . esc_html( $student->user_email ) . '</td>';
                    echo '<td>';
                    echo '<a href="' . esc_url( $download_url ) . '" class="button button-primary">Descargar PDF</a> ';
                    echo '<a href="' . esc_url( $email_url ) . '" class="button">Enviar por correo</a>';
                    echo '</td>';
                    echo '</tr>';
                }
                echo '</tbody></table>';
            }
        }
        ?>
    </div>
    <?php
}

function tcp_pdf_get_enrolled_students( $course_id ) {
    $enrollments = get_posts( array(
        'post_type'      => 'tutor_enrolled',
        'post_parent'    => $course_id,
        'post_status'    => 'completed',
        'posts_per_page' => -1,
        'fields'         => 'ids',
    ) );

    if ( empty( $enrollments ) ) {
        $enrollments = get_posts( array(
            'post_type'      => 'tutor_enrolled',
            'post_parent'    => $course_id,
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ) );
    }

    $user_ids = array();
    foreach ( $enrollments as $enrollment_id ) {
        $post = get_post( $enrollment_id );
        if ( $post ) {
            $user_ids[] = $post->post_author;
        }
    }
    $user_ids = array_unique( $user_ids );

    if ( empty( $user_ids ) ) return array();

    return get_users( array( 'include' => $user_ids, 'orderby' => 'display_name' ) );
}

/**
 * =========================================================================
 * DIAGNÓSTICO: prueba paso a paso el descubrimiento automático de la URL
 * del certificado y muestra TODO lo que encontró, para poder identificar
 * a mano el enlace correcto si la detección automática no acierta.
 * =========================================================================
 */
function tcp_pdf_render_diagnostics_page() {
    if ( ! current_user_can( 'manage_options' ) ) return;

    $courses = get_posts( array(
        'post_type'      => 'courses',
        'post_status'    => 'publish',
        'posts_per_page' => -1,
        'orderby'        => 'title',
        'order'          => 'ASC',
    ) );

    $selected_course = isset( $_GET['course_id'] ) ? intval( $_GET['course_id'] ) : 0;
    $selected_user   = isset( $_GET['user_id'] ) ? intval( $_GET['user_id'] ) : 0;
    ?>
    <div class="wrap">
        <h1>Diagnóstico de detección de certificado</h1>
        <p>Elige un curso y un alumno inscrito para ver exactamente qué páginas prueba el plugin y qué enlaces encuentra en cada una.</p>

        <form method="get">
            <input type="hidden" name="page" value="tcp-pdf-diagnostics" />
            <table class="form-table" style="max-width:700px;">
                <tr>
                    <th style="width:160px;"><label for="course_id">Curso</label></th>
                    <td>
                        <select name="course_id" id="course_id" onchange="this.form.submit()">
                            <option value="">— Selecciona un curso —</option>
                            <?php foreach ( $courses as $course ) : ?>
                                <option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $selected_course, $course->ID ); ?>>
                                    <?php echo esc_html( $course->post_title ); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <?php if ( $selected_course ) :
                    $students = tcp_pdf_get_enrolled_students( $selected_course );
                    ?>
                    <tr>
                        <th><label for="user_id">Alumno</label></th>
                        <td>
                            <select name="user_id" id="user_id" onchange="this.form.submit()">
                                <option value="">— Selecciona un alumno —</option>
                                <?php foreach ( $students as $student ) : ?>
                                    <option value="<?php echo esc_attr( $student->ID ); ?>" <?php selected( $selected_user, $student->ID ); ?>>
                                        <?php echo esc_html( $student->display_name ); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                <?php endif; ?>
            </table>
        </form>

        <?php
        if ( $selected_course && $selected_user ) {
            tcp_pdf_run_diagnostics( $selected_user, $selected_course );
        }
        ?>
    </div>
    <?php
}

function tcp_pdf_diag_print_links( $links, $limit = 40 ) {
    if ( empty( $links ) ) {
        echo '<p><em>No se encontraron enlaces.</em></p>';
        return;
    }
    echo '<table class="widefat striped" style="margin:10px 0 20px;"><thead><tr><th style="width:50%;">Href</th><th>Texto del enlace</th></tr></thead><tbody>';
    $i = 0;
    foreach ( $links as $l ) {
        if ( $i++ >= $limit ) break;
        echo '<tr><td><code>' . esc_html( $l['href'] ) . '</code></td><td>' . esc_html( $l['text'] ) . '</td></tr>';
    }
    echo '</tbody></table>';
}

function tcp_pdf_run_diagnostics( $user_id, $course_id ) {
    $base = home_url( '/' );
    $course_title = get_the_title( $course_id );

    echo '<hr><h2>Resultado del diagnóstico</h2>';
    echo '<p>Curso: <strong>' . esc_html( $course_title ) . '</strong> (ID ' . intval( $course_id ) . ') — Alumno ID ' . intval( $user_id ) . '</p>';

    // Paso 1: dashboard.
    $dashboard_url = home_url( '/dashboard/' );
    echo '<h3>Paso 1 — Abrir ' . esc_html( $dashboard_url ) . '</h3>';
    $dashboard_html = tcp_pdf_http_get_as_user( $dashboard_url, $user_id );
    if ( is_wp_error( $dashboard_html ) ) {
        echo '<div class="notice notice-error inline"><p>Error: ' . esc_html( $dashboard_html->get_error_message() ) . '</p></div>';
        echo '<p>Esto sugiere que la URL base del panel del alumno no es <code>/dashboard/</code> en tu instalación. Revisa qué slug usa tu sitio (por ejemplo podría ser <code>/estudiante/</code>, <code>/mi-cuenta/</code>, etc.) y avísame para ajustarlo.</p>';
        return;
    }
    echo '<p>OK — página cargada (' . number_format( strlen( $dashboard_html ) ) . ' caracteres).</p>';

    echo '<p><strong>Todos los enlaces encontrados en el dashboard</strong> (revisa cuál lleva a la sección de certificados):</p>';
    $all_dashboard_links = tcp_pdf_extract_links( $dashboard_html, null );
    tcp_pdf_diag_print_links( $all_dashboard_links );

    $cert_nav_links = tcp_pdf_extract_links( $dashboard_html, 'certific' );
    echo '<p><strong>De esos, los que contienen "certific" en el href (cubre "certificate" y "certificado"):</strong></p>';
    tcp_pdf_diag_print_links( $cert_nav_links );

    if ( ! empty( $cert_nav_links ) ) {
        $list_url = tcp_pdf_resolve_url( $cert_nav_links[0]['href'], $base );
        echo '<p>➜ El plugin usaría esta URL para el paso 2: <code>' . esc_html( $list_url ) . '</code></p>';
    } else {
        $list_url = home_url( '/dashboard/certificado-de-tutor/' );
        echo '<p>➜ No se encontró un enlace con "certific" en el href, así que el plugin intentaría la URL de respaldo: <code>' . esc_html( $list_url ) . '</code></p>';
    }

    // Paso 2: página de lista de certificados (o respaldo).
    echo '<h3>Paso 2 — Abrir ' . esc_html( $list_url ) . '</h3>';
    $list_html = tcp_pdf_http_get_as_user( $list_url, $user_id );
    if ( is_wp_error( $list_html ) ) {
        echo '<div class="notice notice-error inline"><p>Error: ' . esc_html( $list_html->get_error_message() ) . '</p></div>';
        echo '<p>Revisa en la tabla de enlaces del Paso 1 cuál <em>sí</em> lleva a la sección de certificados o al curso completado, y pégalo (con el ID del curso/alumno reemplazado por <code>{course_id}</code> / <code>{user_id}</code>) en el campo "URL manual del certificado" en Ajustes.</p>';
        return;
    }
    echo '<p>OK — página cargada (' . number_format( strlen( $list_html ) ) . ' caracteres).</p>';

    echo '<p><strong>Todos los enlaces encontrados en esa página:</strong></p>';
    $all_list_links = tcp_pdf_extract_links( $list_html, null );
    tcp_pdf_diag_print_links( $all_list_links );

    echo '<p>Busca en la tabla de arriba el enlace cuyo texto se parezca al nombre del curso ("' . esc_html( $course_title ) . '") o a "Ver certificado" / "Descargar certificado". Ese es el que necesitamos.</p>';
}


add_action( 'admin_post_tcp_generate_certificate', 'tcp_pdf_handle_download' );
add_action( 'admin_post_tcp_email_certificate', 'tcp_pdf_handle_email' );

function tcp_pdf_get_request_params() {
    $course_id   = isset( $_GET['course_id'] ) ? intval( $_GET['course_id'] ) : 0;
    $user_id     = isset( $_GET['user_id'] ) ? intval( $_GET['user_id'] ) : 0;
    $template_id = isset( $_GET['template_id'] ) ? sanitize_text_field( $_GET['template_id'] ) : '';

    check_admin_referer( 'tcp_certificate_' . $user_id . '_' . $course_id );

    if ( ! $course_id || ! $user_id ) {
        wp_die( 'Faltan parámetros.' );
    }

    return array( $course_id, $user_id, $template_id );
}

function tcp_pdf_handle_download() {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'No autorizado.' );

    list( $course_id, $user_id, $template_id ) = tcp_pdf_get_request_params();

    $html = tcp_pdf_fetch_certificate_html( $course_id, $user_id, $template_id );
    if ( is_wp_error( $html ) ) {
        wp_die( 'No se pudo obtener el certificado: ' . esc_html( $html->get_error_message() ) );
    }

    $dompdf = tcp_pdf_render_dompdf( $html );
    $filename = tcp_pdf_build_filename( $course_id, $user_id );

    $dompdf->stream( $filename, array( 'Attachment' => true ) );
    exit;
}

function tcp_pdf_handle_email() {
    if ( ! current_user_can( 'manage_options' ) ) wp_die( 'No autorizado.' );

    list( $course_id, $user_id, $template_id ) = tcp_pdf_get_request_params();

    $html = tcp_pdf_fetch_certificate_html( $course_id, $user_id, $template_id );
    $redirect_base = admin_url( 'admin.php?page=tcp-pdf-generator&course_id=' . $course_id . '&template_id=' . rawurlencode( $template_id ) );

    if ( is_wp_error( $html ) ) {
        wp_die( 'No se pudo obtener el certificado: ' . esc_html( $html->get_error_message() ) );
    }

    $dompdf = tcp_pdf_render_dompdf( $html );
    $filename = tcp_pdf_build_filename( $course_id, $user_id );

    $upload_dir = wp_upload_dir();
    $tmp_dir = trailingslashit( $upload_dir['basedir'] ) . 'tcp-certificates-tmp/';
    if ( ! file_exists( $tmp_dir ) ) {
        wp_mkdir_p( $tmp_dir );
    }
    $tmp_path = $tmp_dir . $filename;
    file_put_contents( $tmp_path, $dompdf->output() );

    $student = get_userdata( $user_id );
    $course  = get_post( $course_id );

    $settings = tcp_pdf_get_settings();
    $placeholders = array(
        '{student_name}' => $student ? $student->display_name : '',
        '{course_title}' => $course ? $course->post_title : '',
    );
    $subject = strtr( $settings['email_subject'], $placeholders );
    $body    = strtr( $settings['email_body'], $placeholders );

    $sent = false;
    if ( $student && is_email( $student->user_email ) ) {
        $sent = wp_mail( $student->user_email, $subject, $body, array(), array( $tmp_path ) );
    }

    @unlink( $tmp_path );

    wp_redirect( $redirect_base . '&tcp_notice=' . ( $sent ? 'email_sent' : 'email_failed' ) );
    exit;
}

function tcp_pdf_build_filename( $course_id, $user_id ) {
    $student = get_userdata( $user_id );
    $course  = get_post( $course_id );
    return sanitize_file_name( 'certificado-' . ( $student ? $student->user_login : $user_id ) . '-' . ( $course ? $course->post_name : $course_id ) . '.pdf' );
}

/**
 * Hace una petición HTTP autenticada como el alumno indicado (cookie de
 * sesión temporal generada server-side), y devuelve el HTML del body.
 */
function tcp_pdf_http_get_as_user( $url, $user_id ) {
    $auth_cookie = wp_generate_auth_cookie( $user_id, time() + 300, 'logged_in' );
    $cookie_name = defined( 'LOGGED_IN_COOKIE' ) ? LOGGED_IN_COOKIE : 'wordpress_logged_in';

    $response = wp_remote_get( $url, array(
        'timeout'   => 30,
        'sslverify' => true,
        'redirection' => 5,
        'headers'   => array( 'Cookie' => $cookie_name . '=' . $auth_cookie ),
    ) );

    if ( is_wp_error( $response ) ) return $response;

    $code = wp_remote_retrieve_response_code( $response );
    if ( $code !== 200 ) {
        return new WP_Error( 'tcp_http_error', 'La página ' . $url . ' respondió con código ' . $code . '.' );
    }

    return wp_remote_retrieve_body( $response );
}

/**
 * Extrae todos los enlaces <a href="..."> de un HTML, opcionalmente
 * filtrando solo los que contengan $needle en el href. Devuelve un array
 * de ['href' => url absoluta, 'text' => texto visible del enlace].
 */
function tcp_pdf_extract_links( $html, $needle = null ) {
    if ( empty( $html ) ) return array();

    libxml_use_internal_errors( true );
    $dom = new DOMDocument();
    $dom->loadHTML( '<?xml encoding="UTF-8">' . $html );
    libxml_clear_errors();
    $xpath = new DOMXPath( $dom );

    $found = array();
    foreach ( $xpath->query( '//a[@href]' ) as $a ) {
        $href = $a->getAttribute( 'href' );
        if ( ! $href || strpos( $href, '#' ) === 0 || stripos( $href, 'javascript:' ) === 0 ) continue;
        if ( $needle && stripos( $href, $needle ) === false ) continue;
        $found[] = array(
            'href' => $href,
            'text' => trim( preg_replace( '/\s+/', ' ', $a->textContent ) ),
        );
    }
    return $found;
}

function tcp_pdf_resolve_url( $href, $base ) {
    if ( strpos( $href, 'http://' ) === 0 || strpos( $href, 'https://' ) === 0 ) {
        return $href;
    }
    return rtrim( $base, '/' ) . '/' . ltrim( $href, '/' );
}

/**
 * DESCUBRIMIENTO AUTOMÁTICO de la URL del certificado, sin que el admin
 * tenga que copiar nada. Navega el panel del alumno como lo haría su
 * propio navegador:
 *   1) Abre /dashboard/ autenticado como ese alumno.
 *   2) Encuentra el enlace a "Mis certificados" (o similar).
 *   3) En esa lista, encuentra el enlace del certificado que corresponde
 *      al curso pedido (por coincidencia de título del curso, o del ID
 *      en el href si aparece).
 * Devuelve la URL final del certificado, o un WP_Error explicando en qué
 * paso falló.
 */
function tcp_pdf_discover_certificate_url( $user_id, $course_id ) {
    $base = home_url( '/' );

    // Paso 1: panel del alumno.
    $dashboard_url = home_url( '/dashboard/' );
    $dashboard_html = tcp_pdf_http_get_as_user( $dashboard_url, $user_id );
    if ( is_wp_error( $dashboard_html ) ) return $dashboard_html;

    $cert_nav_links = tcp_pdf_extract_links( $dashboard_html, 'certific' );

    $list_html = null;
    if ( ! empty( $cert_nav_links ) ) {
        $list_url  = tcp_pdf_resolve_url( $cert_nav_links[0]['href'], $base );
        $list_html = tcp_pdf_http_get_as_user( $list_url, $user_id );
    }

    // Si no se encontró un enlace, o la página a la que apuntaba no cargó,
    // se prueban rutas conocidas (incluye el slug en español que usa TutorLMS
    // en instalaciones con el dashboard traducido).
    if ( empty( $list_html ) || is_wp_error( $list_html ) ) {
        $fallback_slugs = array( 'certificado-de-tutor', 'certificados', 'mis-certificados', 'my-certificates' );
        foreach ( $fallback_slugs as $slug ) {
            $try_url  = home_url( '/dashboard/' . $slug . '/' );
            $try_html = tcp_pdf_http_get_as_user( $try_url, $user_id );
            if ( ! is_wp_error( $try_html ) ) {
                $list_url  = $try_url;
                $list_html = $try_html;
                break;
            }
        }
    }

    if ( empty( $list_html ) || is_wp_error( $list_html ) ) {
        return new WP_Error( 'tcp_no_cert_section', 'No se pudo encontrar la sección "Mis certificados" del panel del alumno. Verifica que el addon de Certificados esté activo en TutorLMS y que este alumno tenga al menos un certificado. Usa la página de Diagnóstico para ver los enlaces reales del dashboard.' );
    }

    // Paso 2: dentro de la lista, ubicar el enlace del curso solicitado.
    $course_title = get_the_title( $course_id );
    $candidates = tcp_pdf_extract_links( $list_html, 'certific' );
    if ( empty( $candidates ) ) {
        $candidates = tcp_pdf_extract_links( $list_html, null );
    }

    $best = null;
    foreach ( $candidates as $link ) {
        if ( $course_title && $link['text'] !== '' && stripos( $link['text'], $course_title ) !== false ) {
            $best = $link;
            break;
        }
        if ( strpos( $link['href'], (string) $course_id ) !== false ) {
            $best = $link;
            break;
        }
    }
    if ( ! $best && count( $candidates ) === 1 ) {
        $best = $candidates[0];
    }

    if ( ! $best ) {
        return new WP_Error(
            'tcp_no_match',
            'Se encontró la lista de certificados del alumno, pero no se pudo identificar cuál corresponde al curso "' . esc_html( $course_title ) . '". Es posible que este alumno no tenga certificado generado para este curso todavía.'
        );
    }

    return tcp_pdf_resolve_url( $best['href'], $base );
}

/**
 * Descarga el HTML real del certificado (descubriendo la URL
 * automáticamente, o usando la URL manual de Ajustes si está configurada
 * como método avanzado/alternativo) y recorta solo el bloque del
 * certificado según el selector CSS.
 */
function tcp_pdf_fetch_certificate_html( $course_id, $user_id, $template_id = '' ) {
    $settings = tcp_pdf_get_settings();

    if ( ! empty( $settings['url_template'] ) ) {
        // Modo avanzado: URL configurada manualmente en Ajustes.
        $url = str_replace(
            array( '{course_id}', '{user_id}', '{template_id}' ),
            array( $course_id, $user_id, $template_id ),
            $settings['url_template']
        );
        if ( $template_id && strpos( $settings['url_template'], '{template_id}' ) === false ) {
            $url = add_query_arg( 'template_id', $template_id, $url );
        }
    } else {
        // Modo automático (por defecto): se descubre la URL navegando el panel del alumno.
        $url = tcp_pdf_discover_certificate_url( $user_id, $course_id );
        if ( is_wp_error( $url ) ) return $url;
    }

    $full_html = tcp_pdf_http_get_as_user( $url, $user_id );
    if ( is_wp_error( $full_html ) ) return $full_html;

    $inner_html = tcp_pdf_extract_by_selector( $full_html, $settings['css_selector'] );
    if ( ! $inner_html ) {
        return new WP_Error( 'tcp_selector_not_found', 'Se encontró y abrió la página del certificado, pero no se pudo aislar su contenido con el selector CSS configurado. Ajusta el selector en Ajustes.' );
    }

    $base = trailingslashit( parse_url( $url, PHP_URL_SCHEME ) . '://' . parse_url( $url, PHP_URL_HOST ) );
    $inner_html = preg_replace( '/src="\//', 'src="' . $base, $inner_html );

    preg_match_all( '/<link[^>]+rel=["\']stylesheet["\'][^>]*>/i', $full_html, $links );
    $styles_html = implode( "\n", $links[0] );
    $styles_html = preg_replace( '/href="\//', 'href="' . $base, $styles_html );

    return '<!DOCTYPE html><html><head><meta charset="UTF-8">' . $styles_html . '</head><body>' . $inner_html . '</body></html>';
}

function tcp_pdf_extract_by_selector( $html, $selector_list ) {
    if ( empty( $html ) ) return false;

    $selectors = array_map( 'trim', explode( ',', $selector_list ) );

    libxml_use_internal_errors( true );
    $dom = new DOMDocument();
    $dom->loadHTML( '<?xml encoding="UTF-8">' . $html );
    libxml_clear_errors();
    $xpath = new DOMXPath( $dom );

    foreach ( $selectors as $selector ) {
        $node = null;
        if ( strpos( $selector, '#' ) === 0 ) {
            $id = substr( $selector, 1 );
            $node = $xpath->query( "//*[@id='{$id}']" )->item( 0 );
        } elseif ( strpos( $selector, '.' ) === 0 ) {
            $class = substr( $selector, 1 );
            $node = $xpath->query( "//*[contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')]" )->item( 0 );
        }
        if ( $node ) return $dom->saveHTML( $node );
    }
    return false;
}

/**
 * Instancia y renderiza dompdf a partir del HTML dado. Devuelve el objeto
 * Dompdf ya renderizado (para stream() o output()).
 */
function tcp_pdf_render_dompdf( $html ) {
    if ( ! class_exists( '\Dompdf\Dompdf' ) ) {
        wp_die( 'dompdf no está instalado. Ejecuta "composer require dompdf/dompdf" dentro de la carpeta de este plugin.' );
    }

    $settings = tcp_pdf_get_settings();

    $options = new \Dompdf\Options();
    $options->set( 'isRemoteEnabled', true );
    $options->set( 'isHtml5ParserEnabled', true );
    $options->set( 'defaultFont', 'DejaVu Sans' );

    $dompdf = new \Dompdf\Dompdf( $options );
    $dompdf->loadHtml( $html, 'UTF-8' );
    $dompdf->setPaper( $settings['paper_size'], $settings['orientation'] );
    $dompdf->render();

    return $dompdf;
}
