<?php

namespace Miraheze\RequestCustomDomain;

enum RequestType: string {

	case Domain = 'domain';
	case Redirect = 'redirect';
}
