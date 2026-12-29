<?php

namespace Dcat\Admin\Form\Field;

use Dcat\Admin\Exception\AdminException;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

trait ImageField
{
    /**
     * Intervention calls.
     *
     * @var array
     */
    protected array $interventionCalls = [];

    /**
     * Thumbnail settings.
     *
     * @var array
     */
    protected array $thumbnails = [];

    protected static array $interventionAlias = [
        'filling'   => 'fill',
        'greyscale' => 'grayscale',
    ];

    /**
     * Create a new image manager instance.
     *
     * @return ImageManager
     */
    protected function createImageManager(): ImageManager
    {
        return new ImageManager(new Driver());
    }

    /**
     * Read an image from the given source.
     *
     * Intervention Image 4.x replaces `read()` with `decode()`.
     *
     * @param  ImageManager  $manager
     * @param  mixed  $source
     * @return mixed
     */
    protected function readImage(ImageManager $manager, mixed $source): mixed
    {
        return method_exists($manager, 'read')
            ? $manager->read($source)
            : $manager->decode($source);
    }

    /**
     * Resolve an Intervention call for the installed major version.
     *
     * @param  ImageInterface  $image
     * @param  string  $method
     * @param  array  $arguments
     * @return array
     */
    protected function resolveInterventionCall(ImageInterface $image, string $method, array $arguments): array
    {
        if (method_exists($image, $method)) {
            return [$method, $arguments];
        }

        if ($method === 'flop' && method_exists($image, 'flip')) {
            return ['flip', [\Intervention\Image\Direction::VERTICAL]];
        }

        return [static::$interventionAlias[$method] ?? $method, $arguments];
    }

    /**
     * Execute Intervention calls.
     *
     * @param  string  $target
     * @param  string  $mime
     * @return string
     */
    public function callInterventionMethods(string $target, string $mime): string
    {
        if (! empty($this->interventionCalls)) {
            $manager = $this->createImageManager();
            $image = $this->readImage($manager, $target);

            foreach ($this->interventionCalls as $call) {
                [$method, $arguments] = $this->resolveInterventionCall($image, $call['method'], $call['arguments']);

                $image = call_user_func_array([$image, $method], $arguments);
            }

            file_put_contents($target, (string) $image->encode());
        }

        return $target;
    }

    /**
     * Call intervention methods.
     *
     * @param  string  $method
     * @param  array  $arguments
     * @return $this
     *
     * @throws \Exception
     */
    public function __call($method, $arguments)
    {
        if (static::hasMacro($method)) {
            return parent::__call($method, $arguments);
        }

        if (! class_exists(ImageManager::class)) {
            throw new AdminException('To use image handling and manipulation, please install [intervention/image] first.');
        }

        $this->interventionCalls[] = [
            'method'    => $method,
            'arguments' => $arguments,
        ];

        return $this;
    }

    /**
     * @param  array|string  $name
     * @param  int|null  $width
     * @param  int|null  $height
     * @return $this
     */
    public function thumbnail(array|string $name, ?int $width = null, ?int $height = null): static
    {
        if (func_num_args() == 1 && is_array($name)) {
            foreach ($name as $key => $size) {
                if (count($size) >= 2) {
                    $this->thumbnails[$key] = $size;
                }
            }
        } elseif (func_num_args() == 3) {
            $this->thumbnails[$name] = [$width, $height];
        }

        return $this;
    }

    /**
     * Destroy original thumbnail files.
     *
     * @param  null  $file
     * @param  bool  $force
     * @return void.
     * @throws \Exception
     */
    public function destroyThumbnail($file = null, bool $force = false): void
    {
        if ($this->retainable && ! $force) {
            return;
        }

        $file = $file ?: $this->original;
        if (! $file) {
            return;
        }

        if (is_array($file)) {
            foreach ($file as $f) {
                $this->destroyThumbnail($f, $force);
            }

            return;
        }

        foreach ($this->thumbnails as $name => $_) {
            $ext = pathinfo($file, PATHINFO_EXTENSION);
            $path = Str::replaceLast('.'.$ext, '', $file);
            $path = $path.'-'.$name.'.'.$ext;

            if ($this->getStorage()->exists($path)) {
                $this->getStorage()->delete($path);
            }
        }
    }

    /**
     * Upload file and delete original thumbnail files.
     *
     * @param  UploadedFile  $file
     * @return $this
     * @throws \Exception
     */
    protected function uploadAndDeleteOriginalThumbnail(UploadedFile $file): static
    {
        $manager = $this->createImageManager();

        foreach ($this->thumbnails as $name => $size) {
            $ext    = pathinfo($this->name, PATHINFO_EXTENSION);
            $path   = Str::replaceLast('.'.$ext, '', $this->name);
            $path   = $path.'-'.$name.'.'.$ext;
            $image  = $this->readImage($manager, $file);
            $action = $size[2] ?? 'scale';
            $image->$action($size[0], $size[1]);

            if (! is_null($this->storagePermission)) {
                $this->getStorage()->put("{$this->getDirectory()}/$path", (string) $image->encode(),
                    $this->storagePermission);
            } else {
                $this->getStorage()->put("{$this->getDirectory()}/$path", (string) $image->encode());
            }
        }

        if (! is_array($this->original)) {
            $this->destroyThumbnail();
        }

        return $this;
    }
}
