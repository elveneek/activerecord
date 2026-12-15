<?php

namespace Elveneek\Metadata;

/** Reading a selected column. A getX accessor is represented by its method name. */
enum AttributeReader
{
    case Stored;
    case ModelMethod;
    case Custom;
}
