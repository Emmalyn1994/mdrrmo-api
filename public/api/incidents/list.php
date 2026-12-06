<?php
// IMPORTANT: This must be the very first content in the file.
// Save as UTF-8 without BOM.

ini_set('display_errors', '0');
ini_set('log_errors', '1');

ob_start();

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

function sendJson($statusCode, $payload) {
    if (ob_get_length()) {
        ob_clean();
    }

    http_response_code($statusCode);

    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

// Handle browser preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    sendJson(200, ['success' => true]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    sendJson(405, [
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);
}

try {
    $databaseFile = dirname(__DIR__, 2) . '/src/db_connection.php';

    if (!file_exists($databaseFile)) {
        throw new Exception('Database connection file not found: ' . $databaseFile);
    }

    require_once $databaseFile;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new Exception('PDO connection variable $pdo is unavailable.');
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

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

    $incidents = $stmt->fetchAll();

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
        'Incident API Error: ' .
        $e->getMessage() .
        ' in ' . $e->getFile() .
        ' on line ' . $e->getLine()
    );

    sendJson(500, [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}
