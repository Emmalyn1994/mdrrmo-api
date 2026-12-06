
<?php
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

// Handle browser preflight requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);

    echo json_encode([
        'success' => false,
        'message' => 'Method not allowed. Use GET.'
    ]);

    exit;
}

try {
    /*
     * Load database connection.
     *
     * Expected structure:
     * /var/www/
     *   ├── api/
     *   │   └── incidents/
     *   │       └── list.php
     *   └── src/
     *       └── db_connection.php
     *
     * dirname(__DIR__, 2) moves from:
     * /var/www/api/incidents
     * to:
     * /var/www
     */
    $databaseFile = dirname(__DIR__, 2) . '/src/db_connection.php';

    if (!file_exists($databaseFile)) {
        throw new Exception(
            'Database connection file not found: ' . $databaseFile
        );
    }

    require_once $databaseFile;

    /*
     * The connection file is expected to provide a PDO
     * connection named $pdo.
     */
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new Exception(
            'Database connection is unavailable. Check db_connection.php.'
        );
    }

    /*
     * Retrieve incident reports.
     *
     * Adjust table or column names below if your actual
     * database schema uses different names.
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
        FROM incident_reports
        ORDER BY reported_at DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute();

    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
     * Normalize the returned records.
     */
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

    http_response_code(200);

    echo json_encode([
        'success' => true,
        'message' => 'Incident reports retrieved successfully.',
        'count' => count($data),
        'data' => $data
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

} catch (Throwable $e) {
    error_log('Incident API Error: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check the Render server logs.'
    ]);
}
