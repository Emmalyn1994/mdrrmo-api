<?php
declare(strict_types=1);

// MDRRMO Incident Listing API
// Endpoint: GET /api/incidents/list.php
// Database table: public.emergency_incidents

ini_set('display_errors', '0');
ini_set('log_errors', '1');

ob_start();

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

function sendJson(int $status, array $payload): never
{
    if (ob_get_level() > 0) {
        ob_clean();
    }

    http_response_code($status);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// Handle browser preflight requests.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Only GET is permitted.
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET, OPTIONS');

    sendJson(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);
}

try {

    /*
     * DATABASE CONNECTION
     *
     * Expected project structure:
     *
     * project/
     * ├── src/
     * │   └── db_connection.php
     * └── api/
     *     └── incidents/
     *         ├── create.php
     *         └── list.php
     */

    $databaseFile = dirname(__DIR__, 2) . '/src/db_connection.php';

    if (!is_file($databaseFile)) {
        throw new RuntimeException(
            'Database connection file not found: ' . $databaseFile
        );
    }

    require_once $databaseFile;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() function is unavailable.'
        );
    }

    // Get actual PostgreSQL connection.
    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Invalid database connection returned.'
        );
    }

    /*
     * IMPORTANT:
     * This is the SAME table used by create.php.
     *
     * Do not change the table name unless your actual
     * PostgreSQL schema confirms a different table.
     */

    $sql = "
        SELECT
            incident_id,
            emergency_type,
            description,
            persons_affected,
            latitude,
            longitude,
            gps_accuracy,
            status,
            reported_at
        FROM public.emergency_incidents
        ORDER BY reported_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute();

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $data = [];

    foreach ($incidents as $row) {

        $data[] = [
            'incident_id' => isset($row['incident_id'])
                ? (int) $row['incident_id']
                : null,

            'emergency_type' => $row['emergency_type'] ?? 'Other',

            'description' => $row['description'] ?? '',

            'persons_affected' => isset($row['persons_affected'])
                ? (int) $row['persons_affected']
                : 0,

            'latitude' => isset($row['latitude'])
                ? (float) $row['latitude']
                : null,

            'longitude' => isset($row['longitude'])
                ? (float) $row['longitude']
                : null,

            'gps_accuracy' => isset($row['gps_accuracy'])
                ? (float) $row['gps_accuracy']
                : null,

            'status' => $row['status'] ?? 'reported',

            'reported_at' => $row['reported_at'] ?? null
        ];
    }

    // Return successful response.
    sendJson(200, [
        'success' => true,
        'message' => 'Incident reports retrieved successfully.',
        'count' => count($data),
        'data' => $data
    ]);

} catch (Throwable $e) {

    // Detailed error is available only in Render logs.
    error_log(
        'MDRRMO Incident API Error: ' .
        get_class($e) . ': ' .
        $e->getMessage() .
        ' at ' .
        $e->getFile() .
        ':' .
        $e->getLine()
    );

    sendJson(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}
