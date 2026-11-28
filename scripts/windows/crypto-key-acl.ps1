param(
    [Parameter(Mandatory = $true)]
    [ValidateSet('apply', 'check')]
    [string] $Action,

    [Parameter(Mandatory = $true)]
    [string] $Path,

    [Parameter(Mandatory = $true)]
    [ValidateSet('Directory', 'File')]
    [string] $Kind
)

$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = [System.Text.UTF8Encoding]::new($false)
$OutputEncoding = [Console]::OutputEncoding

$errors = [System.Collections.Generic.List[string]]::new()
$currentSid = ''
$ownerSid = ''

try {
    $itemType = if ($Kind -eq 'Directory') { 'Container' } else { 'Leaf' }

    if (-not (Test-Path -LiteralPath $Path -PathType $itemType)) {
        throw "Path tidak ditemukan atau tipenya salah: $Path"
    }

    $identity = [System.Security.Principal.WindowsIdentity]::GetCurrent()
    if ($null -eq $identity.User) {
        throw 'SID akun Windows yang menjalankan PHP tidak dapat ditentukan.'
    }

    $currentSid = $identity.User.Value
    $acl = Get-Acl -LiteralPath $Path
    $ownerSid = $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value

    if ($ownerSid -ne $currentSid) {
        throw "Path harus dimiliki akun proses PHP (SID $currentSid), tetapi owner saat ini adalah $ownerSid."
    }

    $allowedSids = @($currentSid, 'S-1-5-18', 'S-1-5-32-544') | Select-Object -Unique
    $inheritance = [System.Security.AccessControl.InheritanceFlags]::None

    if ($Kind -eq 'Directory') {
        $inheritance = [System.Enum]::Parse(
            [System.Security.AccessControl.InheritanceFlags],
            'ContainerInherit, ObjectInherit'
        )
    }

    if ($Action -eq 'apply') {
        $acl.SetAccessRuleProtection($true, $false)

        foreach ($existingRule in @($acl.Access)) {
            [void] $acl.RemoveAccessRuleSpecific($existingRule)
        }

        foreach ($sidValue in $allowedSids) {
            $sid = [System.Security.Principal.SecurityIdentifier]::new($sidValue)
            $rule = [System.Security.AccessControl.FileSystemAccessRule]::new(
                $sid,
                [System.Security.AccessControl.FileSystemRights]::FullControl,
                $inheritance,
                [System.Security.AccessControl.PropagationFlags]::None,
                [System.Security.AccessControl.AccessControlType]::Allow
            )
            $acl.AddAccessRule($rule)
        }

        Set-Acl -LiteralPath $Path -AclObject $acl
        $acl = Get-Acl -LiteralPath $Path
    }

    if (-not $acl.AreAccessRulesProtected) {
        $errors.Add('ACL masih mewarisi permission dari parent.')
    }

    $rules = @($acl.GetAccessRules(
        $true,
        $true,
        [System.Security.Principal.SecurityIdentifier]
    ))

    if ($rules.Count -ne $allowedSids.Count) {
        $errors.Add('ACL harus hanya berisi akun aplikasi, SYSTEM, dan Administrators.')
    }

    foreach ($rule in $rules) {
        $invalidRule = (
            ($allowedSids -notcontains $rule.IdentityReference.Value) -or
            ($rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow) -or
            ($rule.FileSystemRights -ne [System.Security.AccessControl.FileSystemRights]::FullControl) -or
            ($rule.InheritanceFlags -ne $inheritance) -or
            ($rule.PropagationFlags -ne [System.Security.AccessControl.PropagationFlags]::None) -or
            $rule.IsInherited
        )

        if ($invalidRule) {
            $errors.Add('ACL berisi entri yang tidak sesuai kebijakan key ML-KEM.')
            break
        }
    }

    foreach ($sidValue in $allowedSids) {
        $hasSid = $false

        foreach ($rule in $rules) {
            if ($rule.IdentityReference.Value -eq $sidValue) {
                $hasSid = $true
                break
            }
        }

        if (-not $hasSid) {
            $errors.Add("ACL tidak memberikan FullControl kepada SID yang diwajibkan: $sidValue")
        }
    }
} catch {
    $errors.Add($_.Exception.Message)
}

$result = [ordered]@{
    safe = ($errors.Count -eq 0)
    errors = @($errors.ToArray())
    current_sid = $currentSid
    owner_sid = $ownerSid
}

Write-Output ($result | ConvertTo-Json -Compress -Depth 4)

if ($errors.Count -gt 0) {
    exit 1
}

exit 0
