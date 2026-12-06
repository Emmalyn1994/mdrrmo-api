<?php
// Save this file as UTF-8 without BOM.
// Make sure there is nothing before <?php.

ini_set('display_errors', '0');
ini_set('log_errors', '1');

ob_start();

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

function sendJson(int $status, array $payload): void
{
    if (ob_get_level() > 0) {
        ob_clean();
    }

    http_response_code($status);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// Handle browser preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJson(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);
}

try {
    // Load database connection helper
    $databaseFile = dirname(__DIR__, 2) . '/src/db_connection.php';

    if (!file_exists($databaseFile)) {
        throw new RuntimeException('Database connection file not found.');
    }

    require_once $databaseFile;

    // IMPORTANT: Your db_connection.php provides this function.
    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'getDatabaseConnection() function is unavailable.'
        );
    }

    // Establish the actual PDO connection.
    $pdo = getDatabaseConnection();

    if (!($pdo instanceof PDO)) {
        throw new RuntimeException('Invalid database connection.');
    }

    // Retrieve incident reports from PostgreSQL.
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
        FROM incident_reports
        ORDER BY reported_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute();

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $data = [];

    foreach ($incidents as $row) {
        $data[] = [
            'incident_id' => isset($row['incident_id'])
                ? (int) $row['incident_id'] : null,

            'emergency_type' => $row['emergency_type'] ?? 'Other',
            'description' => $row['description'] ?? '',

            'persons_affected' => isset($row['persons_affected'])
                ? (int) $row['persons_affected'] : 0,

            'latitude' => isset($row['latitude'])
                ? (float) $row['latitude'] : null,

            'longitude' => isset($row['longitude'])
                ? (float) $row['longitude'] : null,

            'gps_accuracy' => isset($row['gps_accuracy'])
                ? (float) $row['gps_accuracy'] : null,

            'status' => $row['status'] ?? 'reported',
            'reported_at' => $row['reported_at'] ?? null
        ];
    }

    sendJson(200, [
        'success' => true,
        'message' => 'Incident reports retrieved successfully.',
        'count' => count($data),
        'data' => $data
    ]);

} catch (Throwable $e) {
    error_log(
        'MDRRMO Incident API Error: ' .
        $e->getMessage() .
        ' at ' . $e->getFile() .
        ':' . $e->getLine()
    );

    sendJson(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}
