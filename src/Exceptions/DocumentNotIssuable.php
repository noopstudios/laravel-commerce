<?php

namespace Noop\Commerce\Exceptions;

/**
 * The payable's document cannot be issued as things are, and asking again changes nothing: someone
 * must act (the order's data, or the document in Moloni).
 */
class DocumentNotIssuable extends CommerceException {}
