<?php

namespace App\Services\Delivery;

use App\Models\ClientChannel;
use App\Support\NetworkGuard;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use League\Flysystem\Filesystem;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\Ftp\FtpConnectionOptions;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;

class FtpDiskFactory
{
    public function make(ClientChannel $channel): FilesystemAdapter
    {
        if ($channel->type !== 'ftp') {
            throw new InvalidArgumentException("Channel type must be 'ftp'.");
        }

        $config = $channel->config ?? [];

        $host = $config['host'] ?? null;
        $username = $config['username'] ?? null;

        if (empty($host)) {
            throw new InvalidArgumentException('Missing host in channel config.');
        }
        if (empty($username)) {
            throw new InvalidArgumentException('Missing username in channel config.');
        }

        $port = (int) ($config['port'] ?? 21);
        NetworkGuard::assertSafeHost((string) $host, $port);
        $authType = $config['auth_type'] ?? ($port === 22 ? 'sftp' : 'ftp');

        $password = $config['password'] ?? null;
        if ($password) {
            try {
                $password = Crypt::decryptString($password);
                $config['password'] = $password;
            } catch (DecryptException $e) {
                // Backward compatibility: use plaintext
            }
        }
        $privateKey = $config['privateKey'] ?? null;
        $passphrase = $config['passphrase'] ?? null;

        if ($authType === 'sftp') {
            if (! $privateKey && ! $password) {
                throw new InvalidArgumentException('Missing password or privateKey for SFTP connection.');
            }
        } else {
            if (! $password) {
                throw new InvalidArgumentException('Missing password for FTP connection.');
            }
        }

        if (! app()->isProduction()) {
            $testDir = storage_path('app/testing-sftp');
            if (! is_dir($testDir)) {
                @mkdir($testDir, 0777, true);
            }
            $adapter = new LocalFilesystemAdapter($testDir);
            $driver = new Filesystem($adapter);

            return new FilesystemAdapter($driver, $adapter, $config);
        }

        if ($authType === 'sftp') {
            $providerOptions = [
                'host' => $host,
                'username' => $username,
                'port' => $port,
                'timeout' => $config['timeout'] ?? 30,
            ];

            if ($privateKey) {
                $providerOptions['privateKey'] = $privateKey;
                if ($passphrase) {
                    $providerOptions['passphrase'] = $passphrase;
                }
            } else {
                $providerOptions['password'] = $password;
            }

            $provider = SftpConnectionProvider::fromArray($providerOptions);
            $adapter = new SftpAdapter($provider, '/');
        } else {
            $options = FtpConnectionOptions::fromArray([
                'host' => $host,
                'root' => '/',
                'username' => $username,
                'password' => $password,
                'port' => $port,
                'passive' => $config['passive'] ?? true,
                'ssl' => $config['ssl'] ?? false,
                'timeout' => $config['timeout'] ?? 30,
            ]);
            $adapter = new FtpAdapter($options);
        }

        $driver = new Filesystem($adapter);

        return new FilesystemAdapter($driver, $adapter, $config);
    }
}
