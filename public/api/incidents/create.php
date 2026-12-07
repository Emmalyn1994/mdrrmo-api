<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 * POST /api/incidents/create.php
 *
 * Inserts an emergency report into public.emergency_incidents.
 * Creates the required PostGIS geom value from longitude/latitude.
 */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-khps.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    exit;
}

/**
 * Reads input from $_POST or JSON body, checking primary keys and optional aliases.
 */
function getInputValue(array $data, array $keys, mixed $default = null): mixed
{
    foreach ($keys as $key) {
        if (array_key_exists($key, $data) && $data[$key] !== null) {
            return $data[$key];
        }
    }

    return $default;
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    respond(405, [
        'success' => false,
        'message' => 'Use POST to submit an emergency report.'
    ]);
}

try {
    $dbConnectionPath = __DIR__ . '/../../../src/db_connection.php';
    if (!is_file($dbConnectionPath)) {
        throw new RuntimeException(
            'Database connection file not found at: ' . $dbConnectionPath
        );
    }

    require_once $dbConnectionPath;

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    // Support both FormData ($_POST) and JSON payloads.
    $input = $_POST;
    $contentType = (string)($_SERVER['CONTENT_TYPE'] ?? '');

    if (empty($input) || stripos($contentType, 'application/json') !== false) {
        $rawBody = file_get_contents('php://input');
        if (is_string($rawBody) && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                respond(400, [
                    'success' => false,
                    'message' => 'Invalid JSON request body.'
                ]);
            }
            $input = array_merge($decoded, $_POST);
        }
    }

    $emergencyType = trim((string)getInputValue(
        $input,
        ['emergency_type', 'emergencyType', 'type', 'incident_type'],
        ''
    ));
    $description = trim((string)getInputValue(
        $input,
        ['description', 'details', 'incident_description'],
        ''
    ));
    $personsRaw = getInputValue(
        $input,
        ['persons_affected', 'personsAffected', 'affected_persons', 'num_affected'],
        null
    );
    $latitudeRaw = getInputValue(
        $input,
        ['latitude', 'lat'],
        null
    );
    $longitudeRaw = getInputValue(
        $input,
        ['longitude', 'lng', 'lon'],
        null
    );
    $accuracyRaw = getInputValue(
        $input,
        ['gps_accuracy', 'gpsAccuracy', 'accuracy'],
        null
    );

    $allowedTypes = [
        'Flood',
        'Fire',
        'Landslide',
        'Road Accident',
        'Medical Emergency',
        'Storm/Typhoon',
        'Earthquake',
        'Other'
    ];

    if (!in_array($emergencyType, $allowedTypes, true)) {
        respond(422, [
            'success' => false,
            'message' => 'Please select a valid emergency type.',
            'field' => 'emergency_type'
        ]);
    }

    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.',
            'field' => 'description'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'The description must not exceed 5000 characters.',
            'field' => 'description'
        ]);
    }

    if (
        $personsRaw === null ||
        $personsRaw === '' ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.',
            'field' => 'persons_affected'
        ]);
    }

    if (
        $latitudeRaw === null || $latitudeRaw === '' ||
        $longitudeRaw === null || $longitudeRaw === '' ||
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.',
            'field' => 'coordinates'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;
    $personsAffected = (int)$personsRaw;

    if (
        !is_finite($latitude) || !is_finite($longitude) ||
        $latitude < -90 || $latitude > 90 ||
        $longitude < -180 || $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.',
            'field' => 'coordinates'
        ]);
    }

    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {
        if (!is_numeric($accuracyRaw) || !is_finite((float)$accuracyRaw) || (float)$accuracyRaw < 0) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.',
                'field' => 'gps_accuracy'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    /*
     * Optional photo:
     * Validate the uploaded file. This code does not store the photo.
     * Photo storage needs a separate column or file-storage implementation.
     */
    $photoField = isset($_FILES['photo']) ? 'photo' : (isset($_FILES['image']) ? 'image' : null);

    if ($photoField !== null && $_FILES[$photoField]['error'] !== UPLOAD_ERR_NO_FILE) {
        if ($_FILES[$photoField]['error'] !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'The photo upload failed. Please try again.',
                'field' => $photoField
            ]);
        }

        if ((int)$_FILES[$photoField]['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'The photo must not exceed 5 MB.',
                'field' => $photoField
            ]);
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($_FILES[$photoField]['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.',
                'field' => $photoField
            ]);
        }
    }

    $pdo = getDatabaseConnection();

    /*
     * IMPORTANT:
     * geom is NOT NULL in your database. Build it from longitude
     * first, then latitude, using the WGS84 coordinate reference system.
     */
    $sql = "
        INSERT INTO public.emergency_incidents (
            emergency_type,
            latitude,
            longitude,
            gps_accuracy,
            geom,
            description,
            persons_affected,
            status,
            reported_at,
            updated_at
        )
        VALUES (
            :emergency_type,
            :latitude,
            :longitude,
            :gps_accuracy,
            ST_SetSRID(
                ST_MakePoint(:geom_longitude, :geom_latitude),
                4326
            ),
            :description,
            :persons_affected,
            'reported',
            CURRENT_TIMESTAMP,
            CURRENT_TIMESTAMP
        )
        RETURNING incident_id, reported_at
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        ':emergency_type' => $emergencyType,
        ':latitude' => $latitude,
        ':longitude' => $longitude,
        ':gps_accuracy' => $accuracy,
        ':geom_longitude' => $longitude,
        ':geom_latitude' => $latitude,
        ':description' => $description,
        ':persons_affected' => $personsAffected
    ]);

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'The database did not return the newly created incident.'
        );
    }

    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reported_at' => $incident['reported_at']
    ]);

} catch (Throwable $e) {
    // Keep detailed errors in Render logs, not in the public response.
    error_log(
        'MDRRMO create incident API error: ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
