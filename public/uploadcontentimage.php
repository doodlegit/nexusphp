<?php
require_once("../include/bittorrent.php");
dbconn();
loggedinorreturn();

header('Content-Type: application/json; charset=utf-8');
$respond = static function (int $status, array $response): void {
    http_response_code($status);
    echo json_encode($response, JSON_UNESCAPED_SLASHES);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $respond(405, ['ret' => 1, 'msg' => 'Use POST to upload an image.']);
}

$image = $_FILES['image'] ?? null;
if (
    !is_array($image)
    || !isset($image['error'], $image['tmp_name'], $image['size'])
    || (int) $image['error'] !== UPLOAD_ERR_OK
) {
    $respond(400, ['ret' => 1, 'msg' => 'Choose a valid image to upload.']);
}
if ((int) $image['size'] < 1 || (int) $image['size'] > 5 * 1024 * 1024) {
    $respond(413, ['ret' => 1, 'msg' => 'Images must be no larger than 5 MB.']);
}
if (!is_uploaded_file($image['tmp_name'])) {
    $respond(400, ['ret' => 1, 'msg' => 'The image upload could not be verified.']);
}

$imageInfo = @getimagesize($image['tmp_name']);
$imageExtensions = [
    IMAGETYPE_JPEG => 'jpg',
    IMAGETYPE_PNG => 'png',
    IMAGETYPE_GIF => 'gif',
    IMAGETYPE_WEBP => 'webp',
];
$imageType = is_array($imageInfo) ? ($imageInfo[2] ?? null) : null;
if (!isset($imageExtensions[$imageType])) {
    $respond(415, ['ret' => 1, 'msg' => 'Use a JPEG, PNG, GIF, or WebP image.']);
}

$imageDirectory = getFullDirectory($bitbucket);
if (!is_dir($imageDirectory) || !is_writable($imageDirectory)) {
    $respond(500, ['ret' => 1, 'msg' => 'The local image directory is not writable.']);
}

$filename = 'torrent-content-image-' . bin2hex(random_bytes(16)) . '.' . $imageExtensions[$imageType];
$imagePath = $imageDirectory . DIRECTORY_SEPARATOR . $filename;
if (!move_uploaded_file($image['tmp_name'], $imagePath)) {
    $respond(500, ['ret' => 1, 'msg' => 'The image could not be saved to the server.']);
}

sql_query(
    "INSERT INTO bitbucket (owner, name, added, public) VALUES ("
    . (int) $CURUSER['id'] . ", " . sqlesc($filename) . ", "
    . sqlesc(date("Y-m-d H:i:s")) . ", '1')"
) or sqlerr(__FILE__, __LINE__);

$imageUrl = get_protocol_prefix() . $BASEURL . '/' . trim($bitbucket, '/') . '/' . rawurlencode($filename);
$respond(201, ['ret' => 0, 'msg' => 'Image uploaded.', 'data' => ['url' => $imageUrl]]);
