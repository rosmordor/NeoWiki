<?php

require_once __DIR__ . '/PrototypeMediaRepo.php';

class PrototypeS3MediaBackend extends AmazonS3FileBackend {
	use PrototypeMediaPathMapping;
}
