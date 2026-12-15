<?php
/**
 * Image uploads (products, categories, logo, avatars, payment proofs).
 * Files are checked by content (finfo + getimagesize), never by the name or
 * the browser-supplied type, and stored under a random name.
 *  - Public images: uploads/<folder>/   (script execution disabled by .htaccess)
 *  - Payment proofs: storage/payment_proofs/ (denied by .htaccess, served by an
 *    authenticated script)
 */

const UPLOAD_MAX_BYTES = 5 * 1024 * 1024;
const UPLOAD_MAX_PIXELS = 6000;
const UPLOAD_MIME_EXT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

/** Was a file chosen for this input? (UPLOAD_ERR_NO_FILE means the field was left empty.) */
function upload_present(?array $file): bool
{
    return is_array($file) && isset($file['error']) && !is_array($file['error']) && $file['error'] !== UPLOAD_ERR_NO_FILE;
}

/** Normalise a multi-file input (name="images[]") into a list of single-file arrays. */
function upload_list(?array $files): array
{
    if (!is_array($files) || !isset($files['name']) || !is_array($files['name'])) {
        return [];
    }
    $list = [];
    foreach ($files['name'] as $i => $_) {
        $one = [];
        foreach (['name', 'type', 'tmp_name', 'error', 'size'] as $k) {
            $one[$k] = $files[$k][$i] ?? null;
        }
        if (upload_present($one)) {
            $list[] = $one;
        }
    }
    return $list;
}

/**
 * Validate and store an uploaded image. Returns [path, null] on success (path is
 * relative to the project root) or [null, error message].
 */
function store_image_upload(array $file, string $folder, bool $private = false): array
{
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        return [null, 'The image is larger than 5 MB.'];
    }
    if ($error !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return [null, 'The image could not be uploaded. Please try again.'];
    }
    if ((int) $file['size'] <= 0 || (int) $file['size'] > UPLOAD_MAX_BYTES) {
        return [null, 'The image must be smaller than 5 MB.'];
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!isset(UPLOAD_MIME_EXT[$mime])) {
        return [null, 'Upload a JPG, PNG or WebP image.'];
    }
    $info = @getimagesize($file['tmp_name']);
    if ($info === false || $info[0] < 1 || $info[1] < 1) {
        return [null, 'That file is not a valid image.'];
    }
    if ($info[0] > UPLOAD_MAX_PIXELS || $info[1] > UPLOAD_MAX_PIXELS) {
        return [null, 'The image is too large (maximum 6000 × 6000 pixels).'];
    }
    if (($info['mime'] ?? '') !== $mime) {
        return [null, 'That file is not a valid image.'];
    }
    // Reject files that carry script markup (polyglot images).
    $head = (string) file_get_contents($file['tmp_name'], false, null, 0, 4096);
    if (preg_match('/<\?php|<script|<\?=/i', $head)) {
        return [null, 'That file is not a valid image.'];
    }

    $base = $private ? 'storage/' : 'uploads/';
    $dir = APP_ROOT . '/' . $base . $folder;
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return [null, 'The upload folder is not writable.'];
    }
    $name = bin2hex(random_bytes(16)) . '.' . UPLOAD_MIME_EXT[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        return [null, 'The image could not be saved.'];
    }
    @chmod($dir . '/' . $name, 0644);
    return [$base . $folder . '/' . $name, null];
}

/** Remove a stored upload (only files inside uploads/ or storage/). */
function delete_upload(?string $path): void
{
    if (!$path || !preg_match('#^(uploads|storage)/[a-z_]+/[a-f0-9]{32}\.(jpg|png|webp)$#', $path)) {
        return;
    }
    $full = APP_ROOT . '/' . $path;
    if (is_file($full)) {
        @unlink($full);
    }
}

/** <input type="file"> attributes shared by image fields. */
function image_accept(): string
{
    return 'accept="image/jpeg,image/png,image/webp"';
}
