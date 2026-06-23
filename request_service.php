<?php
require __DIR__ . '/db.php';   // adjust if your db_connect.php lives elsewhere
require __DIR__ . '/lead_matcher.php';

function h($val) {
    return htmlspecialchars($val ?? '', ENT_QUOTES, 'UTF-8');
}

// Reverse geocode lat/lon into the most complete address available using OpenCage
function getAddressFromLatLon($lat, $lon) {
    if (!$lat || !$lon) return null;
    if (!is_numeric($lat) || !is_numeric($lon)) return null;

    $apiKey = "1b27018a21fa4a2a819e0d311f6c182a";
    $url = "https://api.opencagedata.com/geocode/v1/json?q={$lat}+{$lon}&key={$apiKey}&no_annotations=1";

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($response === false || $httpCode !== 200) {
        error_log("OpenCage geocode failed: HTTP {$httpCode}, error: {$curlErr}");
        return null;
    }

    $data = json_decode($response, true);
    if (!$data || empty($data['results'])) return null;

    $result = $data['results'][0];
    $c = $result['components'] ?? [];

    // Build the most complete address from every available piece
    // (drops "unnamed road" since it adds no real information)
    $parts = array_filter([
        $c['house_number'] ?? null,
        (isset($c['road']) && $c['road'] !== 'unnamed road') ? $c['road'] : null,
        $c['residential'] ?? null,
        $c['neighbourhood'] ?? null,
        $c['suburb'] ?? null,
        $c['city_district'] ?? null,
        $c['city'] ?? $c['town'] ?? $c['village'] ?? null,
        $c['state_district'] ?? null,
        $c['state'] ?? null,
        $c['postcode'] ?? null,
        $c['country'] ?? null,
    ]);

    $manualFull = implode(', ', array_unique($parts));
    // Use the API's 'formatted' field if available, otherwise use our manual assembly
    $fullAddress = !empty($result['formatted']) ? $result['formatted'] : $manualFull;

    return [
        'full'     => $fullAddress,
        'city'     => $c['city'] ?? $c['town'] ?? $c['village'] ?? '',
        'district' => $c['city_district'] ?? $c['suburb'] ?? '',
        'state'    => $c['state'] ?? '',
        'pincode'  => $c['postcode'] ?? '',
        'country'  => $c['country'] ?? '',
    ];
}

$resultMessage = '';
$resultType = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $leadName        = trim($_POST['lead_name'] ?? '');
    $leadPhone       = trim($_POST['lead_phone'] ?? '');
    $leadDetails     = trim($_POST['lead_details'] ?? '');
    $leadHouseStreet = trim($_POST['lead_house_street'] ?? ''); // user-typed: house no. + street
    $leadLat         = trim($_POST['lead_lat'] ?? '');
    $leadLon         = trim($_POST['lead_lon'] ?? '');
    $leadLat         = ($leadLat === '') ? null : $leadLat;
    $leadLon         = ($leadLon === '') ? null : $leadLon;

    // Auto-detected address/city/pincode from coordinates (silent, background)
    $addressData = getAddressFromLatLon($leadLat, $leadLon);
    $autoAddress = $addressData['full']    ?? '';
    $leadCity    = $addressData['city']    ?? '';
    $leadPincode = $addressData['pincode'] ?? '';

    // Final address = user's house/street (if given) + auto-detected area/city/state/pincode
    $leadAddress = trim($leadHouseStreet . ($leadHouseStreet && $autoAddress ? ', ' : '') . $autoAddress, ', ');

    if ($leadName === '' || $leadPhone === '') {
        $resultMessage = 'Please fill in your name and phone number.';
        $resultType = 'error';
    } else {

        $winnerId = findBestCustomer($conn, $leadCity, $leadPincode, [], $leadLat, $leadLon, 20);

        if ($winnerId === null) {
            $insert = $conn->prepare("
                INSERT INTO leads (customer_id, lead_name, lead_phone, lead_city, lead_pincode, lead_details, lat, lon, address)
                VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insert->bind_param("sssssdds", $leadName, $leadPhone, $leadCity, $leadPincode, $leadDetails, $leadLat, $leadLon, $leadAddress);
            $insert->execute();
        } else {
            $insert = $conn->prepare("
                INSERT INTO leads (customer_id, lead_name, lead_phone, lead_city, lead_pincode, lead_details, lat, lon, address)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $insert->bind_param("isssssdds", $winnerId, $leadName, $leadPhone, $leadCity, $leadPincode, $leadDetails, $leadLat, $leadLon, $leadAddress);
            $insert->execute();
        }

        $resultMessage = 'Thank you! Your request has been submitted. A service provider will contact you soon.';
        $resultType = 'success';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Request a Service</title>
<style>
* { box-sizing: border-box; }
body {
    margin: 0;
    font-family: 'Segoe UI', Arial, sans-serif;
    background: #f5f6fa;
    min-height: 100vh;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 20px;
}
.form-box {
    background: white;
    width: 100%;
    max-width: 460px;
    padding: 36px 30px;
    border-radius: 10px;
    box-shadow: 0 2px 14px rgba(0,0,0,0.08);
}
h1 { font-size: 20px; margin: 0 0 6px 0; color: #1a1a1a; }
p.sub { font-size: 13.5px; color: #888; margin: 0 0 26px 0; }
label { font-size: 13px; color: #444; font-weight: 600; display: block; margin-bottom: 6px; }
input, textarea {
    width: 100%;
    padding: 12px 14px;
    border: 1px solid #dde1ea;
    border-radius: 6px;
    font-size: 15px;
    margin-bottom: 16px;
    font-family: inherit;
}
input:focus, textarea:focus { outline: none; border-color: #1a3fa0; }
button {
    width: 100%;
    padding: 12px;
    background: #1a3fa0;
    color: white;
    border: none;
    border-radius: 6px;
    font-size: 15px;
    font-weight: 600;
    cursor: pointer;
}
button:hover { background: #122c75; }
button:disabled { background: #9aa8cf; cursor: not-allowed; }
.msg { padding: 12px 16px; border-radius: 6px; font-size: 14px; margin-bottom: 18px; }
.msg.success { background: #e7f7ec; color: #1c7c3d; }
.msg.error { background: #fde8e8; color: #c81e1e; }
small.hint { display: block; margin: -12px 0 16px 0; color: #999; font-size: 12px; }
</style>
</head>
<body>

<div class="form-box">
    <h1>Request a Service</h1>
    <p class="sub">Tell us what you need and we'll connect you with a provider near you.</p>

    <?php if ($resultMessage) { ?>
        <div class="msg <?php echo $resultType; ?>"><?php echo h($resultMessage); ?></div>
    <?php } ?>

    <?php if ($resultType !== 'success') { ?>
    <form method="POST" id="leadForm">
        <label>Your Name</label>
        <input type="text" name="lead_name" required>

        <label>Your Phone Number</label>
        <input type="text" name="lead_phone" required>

        <label>House No. & Street</label>
        <small class="hint">City, area, state and pincode are detected automatically — just add your house/flat number and street so we can find you exactly.</small>
        <input type="text" name="lead_house_street" placeholder="e.g. House 12B, Gali No. 4">

        <label>What do you need help with?</label>
        <textarea name="lead_details" rows="3"></textarea>

        <input type="hidden" name="lead_lat" id="lead_lat">
        <input type="hidden" name="lead_lon" id="lead_lon">

        <button type="submit" id="submitBtn">Submit Request</button>
    </form>
    <?php } ?>
</div>

<script>
// Note: this NEVER blocks the form forever.
// Submit button is disabled only briefly (max 6 seconds) while we try to grab
// location, then it re-enables itself either way — with or without lat/lon.

var locationReady = false;
var form = document.getElementById('leadForm');
var submitBtn = document.getElementById('submitBtn');

function fillLocation(lat, lon) {
    if (locationReady) return; // prevent double-fire from geolocation + timeout race
    locationReady = true;

    var latField = document.getElementById('lead_lat');
    var lonField = document.getElementById('lead_lon');
    if (latField) latField.value = (lat !== null && lat !== undefined) ? lat : '';
    if (lonField) lonField.value = (lon !== null && lon !== undefined) ? lon : '';

    if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.textContent = 'Submit Request';
    }
}

// HTTPS-safe IP-based fallback (used when GPS permission is denied or unavailable)
function fetchIpLocation() {
    fetch('https://ipwho.is/')
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (data && data.success !== false) {
                fillLocation(data.latitude, data.longitude);
            } else {
                fillLocation('', '');
            }
        })
        .catch(function () { fillLocation('', ''); });
}

if (form) {
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Getting location...';
    }

    // Hard safety cap: whatever happens, never block the user more than 6s
    setTimeout(function () {
        fillLocation('', '');
    }, 6000);

    if (navigator.geolocation) {
        navigator.geolocation.getCurrentPosition(
            function (pos) {
                fillLocation(pos.coords.latitude, pos.coords.longitude);
            },
            function () {
                fetchIpLocation();
            },
            { timeout: 5000 }
        );
    } else {
        fetchIpLocation();
    }
}
</script>

</body>
</html>
