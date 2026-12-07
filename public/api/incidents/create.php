
<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Reporting API
 *
 * Endpoint: POST /api/incidents/create.php
 * Database table: public.emergency_incidents
 *
 * Saves emergency reports and GPS coordinates.
 * Validates uploaded photos but does not permanently store them.
 */

ob_start();

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: https://mdrrmo-constituents-khps.hatchable.site');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Access-Control-Max-Age: 86400');

function respond(int $status, array $data): never
{
    if (ob_get_length() !== false) {
        ob_clean();
    }

    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// Handle browser preflight requests.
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

    /*
     * DATABASE CONNECTION
     *
     * Expected structure:
     * project/
     * ├── src/db_connection.php
     * └── api/incidents/create.php
     */

    require_once __DIR__ . '/../../src/db_connection.php';

    if (!function_exists('getDatabaseConnection')) {
        throw new RuntimeException(
            'Database connection helper was not loaded.'
        );
    }

    // Read submitted form fields.
    $emergencyType = trim((string)($_POST['emergency_type'] ?? ''));
    $description = trim((string)($_POST['description'] ?? ''));

    $personsRaw = $_POST['persons_affected'] ?? null;
    $latitudeRaw = $_POST['latitude'] ?? null;
    $longitudeRaw = $_POST['longitude'] ?? null;
    $accuracyRaw = $_POST['gps_accuracy'] ?? null;

    // Allowed emergency categories.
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
            'message' => 'Please select a valid emergency type.'
        ]);
    }

    // Validate description.
    if ($description === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please describe the emergency.'
        ]);
    }

    if (strlen($description) > 5000) {
        respond(422, [
            'success' => false,
            'message' => 'The description must not exceed 5000 characters.'
        ]);
    }

    // Validate affected persons.
    if (
        $personsRaw === null ||
        is_array($personsRaw) ||
        filter_var($personsRaw, FILTER_VALIDATE_INT) === false ||
        (int)$personsRaw < 0
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid number of persons affected.'
        ]);
    }

    // Validate GPS coordinates.
    if (
        $latitudeRaw === null ||
        $longitudeRaw === null ||
        is_array($latitudeRaw) ||
        is_array($longitudeRaw) ||
        !is_numeric($latitudeRaw) ||
        !is_numeric($longitudeRaw)
    ) {
        respond(422, [
            'success' => false,
            'message' => 'Valid GPS latitude and longitude are required.'
        ]);
    }

    $latitude = (float)$latitudeRaw;
    $longitude = (float)$longitudeRaw;
    $personsAffected = (int)$personsRaw;

    if (
        !is_finite($latitude) ||
        !is_finite($longitude) ||
        $latitude < -90 ||
        $latitude > 90 ||
        $longitude < -180 ||
        $longitude > 180
    ) {
        respond(422, [
            'success' => false,
            'message' => 'GPS coordinates are outside the valid range.'
        ]);
    }

    // Validate GPS accuracy.
    $accuracy = null;

    if ($accuracyRaw !== null && $accuracyRaw !== '') {

        if (
            is_array($accuracyRaw) ||
            !is_numeric($accuracyRaw) ||
            !is_finite((float)$accuracyRaw) ||
            (float)$accuracyRaw < 0
        ) {
            respond(422, [
                'success' => false,
                'message' => 'GPS accuracy must be a non-negative number.'
            ]);
        }

        $accuracy = (float)$accuracyRaw;
    }

    /*
     * PHOTO VALIDATION
     *
     * The photo is validated here but is not permanently stored.
     * A storage service or database column is needed to save it.
     */

    if (
        isset($_FILES['photo']) &&
        is_array($_FILES['photo']) &&
        ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE
    ) {

        $photo = $_FILES['photo'];

        if (($photo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            respond(422, [
                'success' => false,
                'message' => 'The photo upload failed. Please try again.'
            ]);
        }

        if (
            empty($photo['tmp_name']) ||
            !is_uploaded_file($photo['tmp_name'])
        ) {
            respond(422, [
                'success' => false,
                'message' => 'Invalid photo upload.'
            ]);
        }

        if ((int)$photo['size'] > 5 * 1024 * 1024) {
            respond(422, [
                'success' => false,
                'message' => 'The photo must not exceed 5 MB.'
            ]);
        }

        if (!class_exists('finfo')) {
            throw new RuntimeException(
                'PHP fileinfo extension is not enabled.'
            );
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($photo['tmp_name']);

        $allowedMimes = [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif'
        ];

        if ($mime === false || !in_array($mime, $allowedMimes, true)) {
            respond(422, [
                'success' => false,
                'message' => 'Upload a JPEG, PNG, WEBP, or GIF image.'
            ]);
        }
    }

    // Establish database connection.
    $pdo = getDatabaseConnection();

    if (!$pdo instanceof PDO) {
        throw new RuntimeException(
            'Database connection did not return a valid PDO instance.'
        );
    }

    /*
     * INSERT INCIDENT
     *
     * Table: public.emergency_incidents
     *
     * Requires:
     * incident_id, emergency_type, latitude, longitude,
     * gps_accuracy, geom, description, persons_affected,
     * status, reported_at, updated_at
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
                ST_MakePoint(
                    CAST(:geom_longitude AS double precision),
                    CAST(:geom_latitude AS double precision)
                ),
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

    $stmt->bindValue(
        ':emergency_type',
        $emergencyType,
        PDO::PARAM_STR
    );

    $stmt->bindValue(':latitude', $latitude);
    $stmt->bindValue(':longitude', $longitude);

    if ($accuracy === null) {
        $stmt->bindValue(':gps_accuracy', null, PDO::PARAM_NULL);
    } else {
        $stmt->bindValue(':gps_accuracy', $accuracy);
    }

    $stmt->bindValue(':geom_longitude', $longitude);
    $stmt->bindValue(':geom_latitude', $latitude);

    $stmt->bindValue(
        ':description',
        $description,
        PDO::PARAM_STR
    );

    $stmt->bindValue(
        ':persons_affected',
        $personsAffected,
        PDO::PARAM_INT
    );

    $stmt->execute();

    $incident = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$incident) {
        throw new RuntimeException(
            'Database did not return the newly created incident.'
        );
    }

    // Successful submission.
    respond(201, [
        'success' => true,
        'message' => 'Emergency report submitted successfully.',
        'incident_id' => (int)$incident['incident_id'],
        'reported_at' => $incident['reported_at']
    ]);

} catch (Throwable $e) {

    // Keep detailed errors in Render logs, not in public responses.
    error_log(
        'MDRRMO Create Incident API Error: ' .
        get_class($e) . ': ' .
        $e->getMessage() .
        ' at ' . $e->getFile() .
        ':' . $e->getLine()
    );

    respond(500, [
        'success' => false,
        'message' => 'Unable to save the emergency report. Check the Render server logs.'
    ]);
}
