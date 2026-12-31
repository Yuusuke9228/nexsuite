<?php
// Call only after authorizing the parent record. Support single browser byte ranges.
final class MediaStream
{
    public static function send(string $path): void
    {
        $root = realpath(dirname(__DIR__).'/uploads');
        $target = realpath(dirname(__DIR__).$path);
        if (!$root || !$target || $target !== $root.substr($path, strlen('/uploads'))
            || !is_file($target) || !in_array($_SERVER['REQUEST_METHOD'], ['GET','HEAD'], true)) {
            http_response_code(404);
            return;
        }
        $mime = [
            'mp4'=>'video/mp4', 'm4v'=>'video/mp4', 'mov'=>'video/quicktime', 'webm'=>'video/webm',
            'ogv'=>'video/ogg', 'ogg'=>'audio/ogg', 'mp3'=>'audio/mpeg', 'wav'=>'audio/wav',
            'm4a'=>'audio/mp4', 'aac'=>'audio/aac', 'png'=>'image/png', 'jpg'=>'image/jpeg',
            'jpeg'=>'image/jpeg', 'webp'=>'image/webp', 'gif'=>'image/gif'
        ][strtolower(pathinfo($target, PATHINFO_EXTENSION))] ?? null;
        if (!$mime) {
            header('Content-Disposition: attachment');
            $mime = 'application/octet-stream';
        }
        $size = filesize($target);
        $start = 0;
        $end = $size - 1;
        header('Accept-Ranges: bytes');
        header('Content-Type: '.$mime);
        if (isset($_SERVER['HTTP_RANGE'])) {
            $valid = preg_match('/^bytes=(\d*)-(\d*)$/D', $_SERVER['HTTP_RANGE'], $range);
            if ($valid) {
                $start = $range[1] === '' ? max(0, $size - (int)$range[2]) : (int)$range[1];
                if ($range[1] !== '' && $range[2] !== '') $end = min($end, (int)$range[2]);
            }
            if (!$valid || $end < $start) {
                http_response_code(416);
                header("Content-Range: bytes */$size");
                return;
            }
            http_response_code(206);
            header("Content-Range: bytes $start-$end/$size");
        }
        $remaining = $end - $start + 1;
        header('Content-Length: '.$remaining);
        if ($_SERVER['REQUEST_METHOD'] === 'HEAD') return;
        $stream = fopen($target, 'rb');
        if (!$stream || fseek($stream, $start) !== 0) {
            http_response_code(500);
            return;
        }
        while ($remaining > 0 && !connection_aborted()) {
            $block = fread($stream, min(1048576, $remaining));
            if ($block === false || $block === '') break;
            echo $block;
            $remaining -= strlen($block);
            flush();
        }
        fclose($stream);
    }
}
